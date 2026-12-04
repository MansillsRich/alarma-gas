<?php
// =====================================================================
//  perfil.php - Datos personales, contraseña y avisos por Telegram
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../avisos.php';
require_once __DIR__ . '/../passkeys.php';
require_once __DIR__ . '/../familia.php';
require_once __DIR__ . '/../fotos.php';

$usuario = exigir_sesion();
$errores_datos = [];
$errores_clave = [];
$errores_telegram = [];
$bot_listo = telegram_configurado() && TELEGRAM_BOT !== '';
$usa_twilio = twilio_configurado();

// "@usuario" o "+56912345678": lo que CallMeBot necesita para llamar por Telegram
function usuario_telegram_valido($texto)
{
    return preg_match('/^@[A-Za-z0-9_]{5,32}$/', $texto) === 1 || preg_match('/^\+[0-9]{8,15}$/', $texto) === 1;
}

try {
    $bd = conectar_bd();

    if (es_post()) {
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'foto' || $accion === 'quitar_foto') {
            $anterior = consultar_fila($bd, 'SELECT foto FROM usuarios WHERE id = ?', 'i', [$usuario['id']])['foto'] ?? null;
            $nueva = null;
            if ($accion === 'foto') {
                [$nueva, $error_foto] = guardar_foto_subida('foto');
                if ($error_foto) {
                    avisar('error', $error_foto);
                    redirigir('perfil.php');
                }
            }
            consultar($bd, 'UPDATE usuarios SET foto = ? WHERE id = ?', 'si', [$nueva, $usuario['id']]);
            borrar_foto($anterior);
            registrar_actividad($bd, null, $usuario['id'], 'foto_cambiada', $nueva ? 'Foto de su perfil' : 'Quitó la foto de su perfil');
            avisar('exito', $nueva ? 'Actualizamos tu foto.' : 'Quitamos tu foto.');
            redirigir('perfil.php');
        } elseif ($accion === 'datos') {
            $nombre = texto_formulario('nombre', 80);
            $telefono = texto_formulario('telefono', 30);
            $solo_digitos = preg_replace('/[\s().-]+/u', '', $telefono);
            if (preg_match('/^9[0-9]{8}$/', $solo_digitos) === 1) {
                $telefono = '+56' . $solo_digitos;
            } elseif (preg_match('/^569[0-9]{8}$/', $solo_digitos) === 1) {
                $telefono = '+' . $solo_digitos;
            }
            if (mb_strlen($nombre) < 2) {
                $errores_datos[] = 'Escribe tu nombre.';
            }
            if ($usa_twilio && $telefono !== '' && normalizar_telefono_e164($telefono) === '') {
                $errores_datos[] = 'Escribe tu teléfono en formato internacional con código de país (por ejemplo +56 9 1234 5678).';
            } elseif (!telefono_valido($telefono)) {
                $errores_datos[] = 'El teléfono solo puede tener números, espacios y el signo +.';
            }
            if (!$errores_datos) {
                $apagar_llamada = ($usa_twilio && $telefono === '') ? 1 : 0;
                consultar(
                    $bd,
                    'UPDATE usuarios SET nombre = ?, telefono = NULLIF(?, \'\'), aviso_llamada = IF(? = 1, 0, aviso_llamada) WHERE id = ?',
                    'ssii',
                    [$nombre, $telefono, $apagar_llamada, $usuario['id']]
                );
                $_SESSION['usuario']['nombre'] = $nombre;
                avisar('exito', 'Guardamos tus datos.');
                redirigir('perfil.php');
            }
        } elseif ($accion === 'clave') {
            $actual = (string) ($_POST['clave_actual'] ?? '');
            $nueva = (string) ($_POST['clave_nueva'] ?? '');
            $nueva2 = (string) ($_POST['clave_nueva2'] ?? '');
            $fila = consultar_fila($bd, 'SELECT clave_hash FROM usuarios WHERE id = ?', 'i', [$usuario['id']]);
            if (!$fila || !password_verify($actual, $fila['clave_hash'])) {
                $errores_clave[] = 'La contraseña actual no es correcta.';
            }
            if (strlen($nueva) < 8) {
                $errores_clave[] = 'La contraseña nueva debe tener al menos 8 caracteres.';
            } elseif ($nueva !== $nueva2) {
                $errores_clave[] = 'Las dos contraseñas nuevas no coinciden.';
            }
            if (!$errores_clave) {
                consultar($bd, 'UPDATE usuarios SET clave_hash = ? WHERE id = ?', 'si', [password_hash($nueva, PASSWORD_DEFAULT), $usuario['id']]);
                consultar($bd, 'DELETE FROM sesiones_recordadas WHERE usuario_id = ?', 'i', [$usuario['id']]);
                session_regenerate_id(true);
                if (!empty($_COOKIE[COOKIE_RECORDAR])) {
                    recordar_sesion($bd, (int) $usuario['id']);
                }
                avisar('exito', 'Cambiaste tu contraseña.');
                redirigir('perfil.php');
            }
        } elseif ($accion === 'passkey_eliminar') {
            $pk_id = leer_entero($_POST['passkey_id'] ?? null, 1, PHP_INT_MAX);
            if ($pk_id !== null) {
                consultar($bd, 'DELETE FROM passkeys WHERE id = ? AND usuario_id = ?', 'ii', [$pk_id, $usuario['id']]);
                avisar('exito', 'Quitamos esa Passkey de tu cuenta.');
            }
            redirigir('perfil.php#passkeys');
        } elseif ($accion === 'llamada_preferencias' && $usa_twilio) {
            $llamada = isset($_POST['aviso_llamada']) ? 1 : 0;
            $tel_guardado = consultar_fila($bd, 'SELECT telefono FROM usuarios WHERE id = ?', 'i', [$usuario['id']])['telefono'] ?? '';
            if ($llamada === 1 && normalizar_telefono_e164($tel_guardado) === '') {
                $errores_telegram[] = 'Para recibir llamadas telefónicas, primero guarda tu teléfono en formato +569... arriba en Tus datos.';
            } else {
                consultar($bd, 'UPDATE usuarios SET aviso_llamada = ? WHERE id = ?', 'ii', [$llamada, $usuario['id']]);
                avisar('exito', 'Guardamos tu preferencia de llamadas.');
                redirigir('perfil.php#telegram');
            }
        } elseif (str_starts_with($accion, 'telegram_') && !$bot_listo && !($usa_twilio && $accion === 'telegram_llamada_prueba')) {
            avisar('error', 'El bot de Telegram todavía no está configurado en el servidor.');
            redirigir('perfil.php#telegram');
        } elseif ($accion === 'telegram_conectar') {
            // Enlace de un solo uso: t.me/<bot>?start=<token>
            consultar(
                $bd,
                'UPDATE usuarios SET telegram_token = ?, telegram_token_creado = NOW() WHERE id = ?',
                'si',
                [codigo_aleatorio(16), $usuario['id']]
            );
            redirigir('perfil.php#telegram');
        } elseif ($accion === 'telegram_preferencias') {
            $llamada = isset($_POST['aviso_llamada']) ? 1 : 0;
            $hora = leer_entero($_POST['resumen_hora'] ?? null, 0, 23);
            if ($hora === null) {
                $errores_telegram[] = 'Elige la hora del resumen.';
            }
            if ($usa_twilio) {
                $tel_guardado = consultar_fila($bd, 'SELECT telefono FROM usuarios WHERE id = ?', 'i', [$usuario['id']])['telefono'] ?? '';
                if ($llamada === 1 && normalizar_telefono_e164($tel_guardado) === '') {
                    $errores_telegram[] = 'Para recibir llamadas telefónicas, primero guarda tu teléfono en formato +569... arriba en Tus datos.';
                }
                if (!$errores_telegram) {
                    consultar(
                        $bd,
                        'UPDATE usuarios SET aviso_informativo = ?, aviso_resumen = ?, resumen_hora = ?, aviso_llamada = ? WHERE id = ?',
                        'iiiii',
                        [isset($_POST['aviso_informativo']) ? 1 : 0, isset($_POST['aviso_resumen']) ? 1 : 0, $hora, $llamada, $usuario['id']]
                    );
                    avisar('exito', 'Guardamos tus preferencias de avisos.');
                    redirigir('perfil.php#telegram');
                }
            } else {
                $alias = trim(texto_formulario('telegram_usuario', 40));
                if ($alias !== '' && $alias[0] !== '@' && $alias[0] !== '+') {
                    $alias = '@' . $alias;
                }
                $alias = str_replace(' ', '', $alias);
                if ($alias !== '' && !usuario_telegram_valido($alias)) {
                    $errores_telegram[] = 'Escribe tu usuario de Telegram como @usuario (5 a 32 letras, números o _) o tu número como +56912345678.';
                }
                if ($llamada === 1 && $alias === '') {
                    $errores_telegram[] = 'Para recibir llamadas escribe tu usuario de Telegram.';
                }
                if (!$errores_telegram) {
                    consultar(
                        $bd,
                        'UPDATE usuarios SET telegram_usuario = NULLIF(?, \'\'), aviso_informativo = ?, aviso_resumen = ?,
                                resumen_hora = ?, aviso_llamada = ?
                         WHERE id = ?',
                        'siiiii',
                        [$alias, isset($_POST['aviso_informativo']) ? 1 : 0, isset($_POST['aviso_resumen']) ? 1 : 0, $hora, $llamada, $usuario['id']]
                    );
                    avisar('exito', 'Guardamos tus preferencias de avisos.');
                    redirigir('perfil.php#telegram');
                }
            }
        } elseif ($accion === 'telegram_prueba') {
            encolar($bd, $usuario['id'], 'telegram', "🔔 <b>Mensaje de prueba</b>\nSi lees esto, los avisos del detector de gas te llegarán aquí.");
            avisar('exito', 'Enviamos un mensaje de prueba a tu Telegram. Debería llegar en unos segundos.');
            redirigir('perfil.php#telegram');
        } elseif ($accion === 'telegram_llamada_prueba') {
            $minutos_espera = $usa_twilio ? 1 : 5;
            $reciente = consultar_fila(
                $bd,
                'SELECT COUNT(*) AS n FROM notificaciones WHERE usuario_id = ? AND canal = \'llamada\' AND creado_en >= NOW() - INTERVAL ? MINUTE',
                'ii',
                [$usuario['id'], $minutos_espera]
            );
            if ($usa_twilio) {
                $fila_u = consultar_fila($bd, 'SELECT nombre, telefono FROM usuarios WHERE id = ?', 'i', [$usuario['id']]);
                $tel_e164 = normalizar_telefono_e164($fila_u['telefono'] ?? '');
                if ($tel_e164 === '') {
                    avisar('error', 'Primero guarda tu teléfono en formato +569... arriba en Tus datos.');
                } elseif ((int) $reciente['n'] > 0) {
                    avisar('error', 'Hace menos de 1 minuto se pidió una llamada de prueba. Espera un momento antes de probar de nuevo.');
                } else {
                    $guion_prueba = construir_guion_prueba($fila_u['nombre'] ?? '');
                    [$ok, , $detalle] = llamar_twilio($tel_e164, $guion_prueba);
                    registrar_notificacion($bd, (int) $usuario['id'], 'llamada', $guion_prueba, $ok ? 'enviada' : 'fallida', $detalle);
                    if ($ok) {
                        avisar('exito', 'Iniciamos la llamada de prueba al ' . $tel_e164 . '. Tu teléfono sonará en unos segundos.');
                    } elseif (str_contains($detalle, '21219')) {
                        avisar('error', 'Twilio rechazó la llamada porque la cuenta es Trial y el número ' . $tel_e164 . ' aún no está verificado en Twilio Console (Verified Caller IDs).');
                    } else {
                        avisar('error', 'No se pudo iniciar la llamada al ' . $tel_e164 . ': ' . $detalle);
                    }
                }
            } else {
                $alias = consultar_fila($bd, 'SELECT telegram_usuario FROM usuarios WHERE id = ?', 'i', [$usuario['id']])['telegram_usuario'];
                if (!$alias) {
                    avisar('error', 'Primero guarda tu usuario de Telegram.');
                } elseif ((int) $reciente['n'] > 0) {
                    avisar('error', 'Hace menos de 5 minutos se pidió una llamada a tu Telegram. Espera unos minutos antes de probar de nuevo.');
                } else {
                    encolar($bd, $usuario['id'], 'llamada', 'Hola, esta es una llamada de prueba del detector de gas. Si la escuchas, las alertas te llamarán así.');
                    avisar('exito', 'Pedimos la llamada de prueba. Puede tardar hasta un minuto en sonar en Telegram.');
                }
            }
            redirigir('perfil.php#telegram');
        } elseif ($accion === 'telegram_desconectar') {
            $chat = consultar_fila($bd, 'SELECT telegram_chat_id FROM usuarios WHERE id = ?', 'i', [$usuario['id']])['telegram_chat_id'];
            if ($usa_twilio) {
                consultar($bd, 'UPDATE usuarios SET telegram_chat_id = NULL WHERE id = ?', 'i', [$usuario['id']]);
            } else {
                consultar($bd, 'UPDATE usuarios SET telegram_chat_id = NULL, aviso_llamada = 0 WHERE id = ?', 'i', [$usuario['id']]);
            }
            if ($chat !== null) {
                enviar_telegram((int) $chat, 'Desconectaste este chat desde la plataforma. Ya no recibirás avisos aquí.');
            }
            avisar('exito', $usa_twilio ? 'Desconectaste Telegram. Tus llamadas telefónicas siguen configuradas según tu preferencia.' : 'Desconectaste Telegram. Ya no recibirás avisos.');
            redirigir('perfil.php#telegram');
        }
    }

    $perfil = consultar_fila(
        $bd,
        'SELECT email, nombre, telefono, foto, creado_en, telegram_chat_id, telegram_usuario, aviso_informativo, aviso_llamada,
                aviso_resumen, resumen_hora,
                IF(telegram_token_creado >= NOW() - INTERVAL 30 MINUTE, telegram_token, NULL) AS telegram_token
         FROM usuarios WHERE id = ?',
        'i',
        [$usuario['id']]
    );
    $ultimos_avisos = consultar_todas(
        $bd,
        'SELECT canal, texto, estado, error, UNIX_TIMESTAMP(creado_en) AS ts FROM notificaciones
         WHERE usuario_id = ? ORDER BY id DESC LIMIT 5',
        'i',
        [$usuario['id']]
    );
    $passkeys = consultar_todas(
        $bd,
        'SELECT id, nombre, UNIX_TIMESTAMP(creado_en) AS creado_ts, UNIX_TIMESTAMP(ultimo_uso) AS uso_ts
         FROM passkeys WHERE usuario_id = ? ORDER BY id DESC',
        'i',
        [$usuario['id']]
    );
    // Mis hogares y mi rol en cada uno (para distinguir mis datos de los de la persona cuidada)
    $mis_hogares = consultar_todas(
        $bd,
        'SELECT h.id, h.nombre, h.persona_nombre, m.rol FROM miembros_hogar m JOIN hogares h ON h.id = m.hogar_id
         WHERE m.usuario_id = ? ORDER BY m.rol DESC, h.nombre',
        'i',
        [$usuario['id']]
    );
} catch (mysqli_sql_exception $error) {
    registrar_error('perfil', $error);
    http_response_code(500);
    exit('No se pudo cargar tu perfil. Inténtalo en unos minutos.');
}

// Si el formulario de datos tuvo errores, se muestra lo que escribió la persona
$reenvio = ($_POST['accion'] ?? '') === 'datos';
$nombre = $reenvio ? texto_formulario('nombre', 80) : $perfil['nombre'];
$telefono = $reenvio ? texto_formulario('telefono', 30) : (string) $perfil['telefono'];
$reenvio_tg = ($_POST['accion'] ?? '') === 'telegram_preferencias';
$reenvio_llamada = $reenvio_tg || ($_POST['accion'] ?? '') === 'llamada_preferencias';
$tg = [
    'usuario'     => $reenvio_tg ? texto_formulario('telegram_usuario', 40) : (string) $perfil['telegram_usuario'],
    'informativo' => $reenvio_tg ? isset($_POST['aviso_informativo']) : (int) $perfil['aviso_informativo'] === 1,
    'resumen'     => $reenvio_tg ? isset($_POST['aviso_resumen']) : (int) $perfil['aviso_resumen'] === 1,
    'llamada'     => $reenvio_llamada ? isset($_POST['aviso_llamada']) : (int) $perfil['aviso_llamada'] === 1,
    'hora'        => $reenvio_tg ? (int) ($_POST['resumen_hora'] ?? 21) : (int) $perfil['resumen_hora'],
];
$conectado = $perfil['telegram_chat_id'] !== null;
$telefono_e164 = normalizar_telefono_e164($perfil['telefono']);
$enlace_tg = ($bot_listo && $perfil['telegram_token']) ? 'https://t.me/' . TELEGRAM_BOT . '?start=' . $perfil['telegram_token'] : null;

encabezado('Perfil', $usuario, 'perfil');
?>
<header class="pagina-cabecera">
    <p class="etiqueta-seccion">Mi perfil</p>
    <div class="persona-cabecera">
        <?= avatar_html($perfil['nombre'], url_foto('u', $usuario['id'], $perfil['foto']), 'avatar-grande') ?>
        <div>
            <h1><?= e($perfil['nombre']) ?></h1>
            <p class="subtitulo"><?= e($perfil['email']) ?><?= $perfil['telefono'] ? ' · ' . e($perfil['telefono']) : '' ?></p>
        </div>
    </div>
</header>

<?php if (fotos_disponibles()): ?>
<section class="tarjeta">
    <h2>Mi foto</h2>
    <form method="post" enctype="multipart/form-data" class="formulario formulario-foto">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="foto">
        <label for="foto">Foto de perfil <span class="opcional">(JPG, PNG o WebP, hasta <?= (int) FOTO_MAX_MB ?> MB)</span></label>
        <input id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" required>
        <button type="submit" class="boton boton-chico">Subir foto</button>
    </form>
    <?php if ($perfil['foto']): ?>
    <form method="post" onsubmit="return confirm('¿Quitar la foto?');">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="quitar_foto">
        <button type="submit" class="enlace-boton">Quitar foto</button>
    </form>
    <?php endif; ?>
    <p class="ayuda">La foto se guarda reducida y sin datos de ubicación. Solo la ven tú y las personas de tus hogares.</p>
</section>
<?php endif; ?>

<section class="tarjeta">
    <h2>Mis hogares</h2>
    <?php if (!$mis_hogares): ?>
    <p class="tenue">Todavía no perteneces a ningún hogar.</p>
    <?php endif; ?>
    <ul class="lista-filas">
    <?php foreach ($mis_hogares as $h): ?>
        <li>
            <div class="fila-principal">
                <a class="fila-titulo" href="hogar.php?id=<?= (int) $h['id'] ?>"><?= e($h['nombre']) ?></a>
                <span class="tenue">
                    <?= $h['rol'] === 'titular' ? 'Titular: administras el hogar' : 'Familiar: ves el estado y recibes alertas' ?>
                    <?php if ($h['persona_nombre']): ?> · cuidas a <a href="persona.php?hogar=<?= (int) $h['id'] ?>"><?= e($h['persona_nombre']) ?></a><?php endif; ?>
                </span>
            </div>
            <span class="insignia<?= $h['rol'] === 'titular' ? ' insignia-ok' : '' ?>"><?= $h['rol'] === 'titular' ? 'Titular' : 'Familiar' ?></span>
        </li>
    <?php endforeach; ?>
    </ul>
</section>

<div class="columnas">
    <section class="tarjeta">
        <h2>Tus datos</h2>
        <?php errores_formulario($errores_datos); ?>
        <form method="post" class="formulario" novalidate>
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="datos">
            <label for="nombre">Nombre</label>
            <input id="nombre" name="nombre" autocomplete="name" required maxlength="80" value="<?= e($nombre) ?>">
            <label for="telefono">Teléfono <span class="opcional">(opcional)</span></label>
            <input id="telefono" name="telefono" type="tel" autocomplete="tel" maxlength="30" value="<?= e($telefono) ?>" placeholder="+56 9 1234 5678">
            <?php if ($usa_twilio): ?><p class="ayuda">Usa formato internacional (por ejemplo <code>+56 9 1234 5678</code>) para recibir llamadas ante una alerta de gas.</p><?php endif; ?>
            <button type="submit" class="boton">Guardar datos</button>
        </form>
    </section>

    <section class="tarjeta">
        <h2>Cambiar contraseña</h2>
        <?php errores_formulario($errores_clave); ?>
        <form method="post" class="formulario" novalidate>
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="clave">
            <label for="clave_actual">Contraseña actual</label>
            <input id="clave_actual" name="clave_actual" type="password" autocomplete="current-password" required>
            <label for="clave_nueva">Contraseña nueva</label>
            <input id="clave_nueva" name="clave_nueva" type="password" autocomplete="new-password" required minlength="8">
            <label for="clave_nueva2">Repite la contraseña nueva</label>
            <input id="clave_nueva2" name="clave_nueva2" type="password" autocomplete="new-password" required minlength="8">
            <button type="submit" class="boton">Cambiar contraseña</button>
        </form>
    </section>
</div>

<section class="tarjeta tarjeta-passkeys" id="passkeys" aria-labelledby="passkeys-titulo">
    <div class="tarjeta-cabecera">
        <h2 id="passkeys-titulo">Acceso rápido (Huella o rostro)</h2>
        <?php if ($passkeys): ?><span class="insignia insignia-ok"><?= count($passkeys) ?> / <?= MAX_PASSKEYS_USUARIO ?> activos</span><?php endif; ?>
    </div>
    <p>Puedes guardar hasta <?= MAX_PASSKEYS_USUARIO ?> dispositivos (Mac, iPhone, Android o PC) para ingresar en un toque con tu huella (Touch ID), reconocimiento facial (Face ID) o PIN del equipo, sin escribir tu correo ni tu contraseña.</p>

    <?php if (!passkeys_disponibles_en_host()): ?>
        <div class="aviso aviso-info passkey-aviso" id="passkey-aviso-localhost">
            <?php if (passkey_rp_id() === '127.0.0.1'): ?>
            Para usar Acceso rápido en desarrollo local, abre <a href="http://localhost:8080/perfil.php#passkeys"><strong>http://localhost:8080/perfil.php#passkeys</strong></a> en vez de <code>127.0.0.1</code>.
            <?php else: ?>
            El acceso biométrico requiere abrir GasSafe por <strong>localhost</strong> (en local) o mediante un dominio seguro con <strong>HTTPS</strong>.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($passkeys): ?>
    <ul class="lista-filas">
        <?php foreach ($passkeys as $pk): ?>
        <li>
            <div class="fila-principal">
                <span class="fila-titulo"><?= e($pk['nombre']) ?></span>
                <span class="ayuda">
                    Vinculado el <?= e(date('d/m/Y H:i', (int) $pk['creado_ts'])) ?>
                    · <?= $pk['uso_ts'] ? 'Último ingreso: ' . e(date('d/m/Y H:i', (int) $pk['uso_ts'])) : 'Listo para usar' ?>
                </span>
            </div>
            <form method="post" onsubmit="return confirm('¿Quitar el acceso rápido de este dispositivo?');">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="passkey_eliminar">
                <input type="hidden" name="passkey_id" value="<?= (int) $pk['id'] ?>">
                <button type="submit" class="boton boton-chico boton-peligro">Quitar</button>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if (passkeys_disponibles_en_host()): ?>
        <?php if (count($passkeys) >= MAX_PASSKEYS_USUARIO): ?>
        <p class="aviso aviso-info passkey-aviso">Ya alcanzaste el límite máximo de <?= MAX_PASSKEYS_USUARIO ?> dispositivos con Acceso rápido. Quita uno de la lista si quieres agregar otro.</p>
        <?php else: ?>
        <div class="passkey-nuevo">
            <label for="passkey-nombre">Nombre de este dispositivo</label>
            <input id="passkey-nombre" type="text" maxlength="80" placeholder="Ej. Mi Mac / Mi iPhone">
            <button type="button" class="boton boton-principal boton-acceso-rapido-perfil" id="boton-passkey-registrar" data-csrf="<?= e(token_csrf()) ?>">
                <svg class="icono" aria-hidden="true"><use href="#i-huella"/></svg>
                <span>Activar acceso rápido</span>
            </button>
            <p class="aviso aviso-error passkey-error" id="passkey-registro-error" role="alert" hidden></p>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="tarjeta tarjeta-telegram" id="telegram" aria-labelledby="telegram-titulo">
    <div class="tarjeta-cabecera">
        <h2 id="telegram-titulo"><?= $usa_twilio ? 'Avisos por Telegram y llamadas' : 'Avisos por Telegram' ?></h2>
        <?php if ($conectado): ?><span class="insignia insignia-ok">Conectado</span><?php endif; ?>
    </div>

    <?php if (!$bot_listo): ?>
        <p class="tenue">El bot de Telegram todavía no está configurado en el servidor.</p>
        <?php if (!empty($usuario['es_admin'])): ?>
        <p class="ayuda">Crea el bot con @BotFather y ejecuta en la instancia: <code>sudo bash servidor/telegram.sh TOKEN_DEL_BOT</code></p>
        <?php endif; ?>
    <?php elseif (!$conectado): ?>
        <p>Recibe en Telegram las alertas de gas, los cortes de conexión y un resumen diario de tus detectores. Cada persona de la familia conecta su propio Telegram desde su cuenta.</p>
        <?php if ($enlace_tg): ?>
        <div class="conectar-telegram">
            <div class="qr" data-qr="<?= e($enlace_tg) ?>" data-qr-titulo="Código QR para conectar Telegram"></div>
            <div>
                <ol class="pasos">
                    <li>Toca el botón (o escanea el código con la cámara del celular).</li>
                    <li>Se abre Telegram con el bot <strong>@<?= e(TELEGRAM_BOT) ?></strong>: toca <strong>Iniciar</strong>.</li>
                    <li>Vuelve aquí y recarga la página.</li>
                </ol>
                <a class="boton boton-principal" href="<?= e($enlace_tg) ?>" target="_blank" rel="noopener">Abrir Telegram</a>
                <p class="ayuda">El enlace sirve una sola vez y dura 30 minutos.</p>
            </div>
        </div>
        <?php else: ?>
        <form method="post">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="telegram_conectar">
            <button type="submit" class="boton boton-principal">Conectar Telegram</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$conectado && $usa_twilio): ?>
        <?php errores_formulario($errores_telegram); ?>
        <form method="post" class="formulario acciones-telegram">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="llamada_preferencias">
            <fieldset class="grupo">
                <legend>Llamada de voz en una alerta de gas</legend>
                <p class="ayuda">Ante una fuga de gas, el sistema realiza una llamada telefónica real al número registrado en tu perfil y lee en español los datos de la emergencia.</p>
                <?php if ($telefono_e164 !== ''): ?>
                <p class="ayuda">Teléfono activo en <strong>Tus datos</strong>: <strong><?= e($telefono_e164) ?></strong>.</p>
                <?php else: ?>
                <p class="ayuda">Para activar las llamadas, primero escribe y guarda tu celular (por ejemplo <code>+56 9 1234 5678</code>) arriba en <strong>Tus datos</strong>.</p>
                <?php endif; ?>
                <label class="casilla"><input type="checkbox" name="aviso_llamada" value="1"<?= $tg['llamada'] ? ' checked' : '' ?>> Llamarme cuando se detecte gas</label>
            </fieldset>
            <button type="submit" class="boton boton-principal">Guardar preferencias</button>
        </form>
        <?php if ($telefono_e164 !== ''): ?>
        <div class="acciones acciones-telegram">
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="telegram_llamada_prueba">
                <button type="submit" class="boton">Probar la llamada</button>
            </form>
        </div>
        <?php endif; ?>
    <?php elseif ($conectado): ?>
        <p>Las alertas de gas y de desconexión de tus hogares te llegan por Telegram<?= $perfil['telegram_usuario'] ? ' (' . e($perfil['telegram_usuario']) . ')' : '' ?>. También puedes escribirle al bot <strong>/estado</strong> o <strong>/resumen</strong>.</p>

        <?php errores_formulario($errores_telegram); ?>
        <form method="post" class="formulario">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="telegram_preferencias">

            <fieldset class="grupo">
                <legend>Qué avisos recibir</legend>
                <label class="casilla"><input type="checkbox" checked disabled> <span>Alertas de gas, equipo sin conexión y su normalización <span class="opcional">(siempre)</span></span></label>
                <label class="casilla"><input type="checkbox" name="aviso_informativo" value="1"<?= $tg['informativo'] ? ' checked' : '' ?>> Reinicios del equipo (por ejemplo, después de un corte de luz)</label>
                <div class="casilla-con-hora">
                    <label class="casilla"><input type="checkbox" name="aviso_resumen" value="1"<?= $tg['resumen'] ? ' checked' : '' ?>> Resumen diario: alertas del día, temperatura, humedad y cortes</label>
                    <label for="resumen_hora" class="oculto">Hora del resumen</label>
                    <select id="resumen_hora" name="resumen_hora">
                        <?php for ($h = 0; $h < 24; $h++): ?>
                        <option value="<?= $h ?>"<?= $h === $tg['hora'] ? ' selected' : '' ?>>a las <?= sprintf('%02d:00', $h) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
            </fieldset>

            <fieldset class="grupo">
                <legend>Llamada de voz en una alerta de gas</legend>
                <?php if ($usa_twilio): ?>
                <p class="ayuda">Ante una fuga de gas, el sistema realiza una llamada telefónica real a tu celular y lee en español los datos de la emergencia (hogar, detector, nivel de gas, temperatura e instrucciones de seguridad).</p>
                <?php if ($telefono_e164 !== ''): ?>
                <p class="ayuda">Teléfono configurado en <strong>Tus datos</strong>: <strong><?= e($telefono_e164) ?></strong>.</p>
                <?php else: ?>
                <p class="ayuda">Para activar las llamadas, primero escribe y guarda tu celular en formato internacional (por ejemplo <code>+56 9 1234 5678</code>) arriba en <strong>Tus datos</strong>.</p>
                <?php endif; ?>
                <label class="casilla"><input type="checkbox" name="aviso_llamada" value="1"<?= $tg['llamada'] ? ' checked' : '' ?>> Llamarme por teléfono cuando se detecte gas</label>
                <?php else: ?>
                <p class="ayuda">Un bot te llama por Telegram y dice qué está pasando, para que no dependas de ver el mensaje. Usa el servicio gratuito CallMeBot: la llamada suena en la app de Telegram (no es una llamada telefónica normal).</p>
                <label for="telegram_usuario">Tu usuario de Telegram</label>
                <input id="telegram_usuario" name="telegram_usuario" maxlength="40" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="@tu_usuario" value="<?= e($tg['usuario']) ?>">
                <p class="ayuda">Antes de activar la llamada, autoriza a CallMeBot una sola vez: abre <a href="https://t.me/CallMeBot_txtbot" target="_blank" rel="noopener">@CallMeBot_txtbot</a> en Telegram y toca <strong>Iniciar</strong>.</p>
                <label class="casilla"><input type="checkbox" name="aviso_llamada" value="1"<?= $tg['llamada'] ? ' checked' : '' ?>> Llamarme cuando se detecte gas</label>
                <?php endif; ?>
            </fieldset>

            <button type="submit" class="boton boton-principal">Guardar preferencias</button>
        </form>

        <div class="acciones acciones-telegram">
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="telegram_prueba">
                <button type="submit" class="boton">Enviar mensaje de prueba</button>
            </form>
            <?php if ($usa_twilio ? $telefono_e164 !== '' : (bool) $perfil['telegram_usuario']): ?>
            <form method="post">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="telegram_llamada_prueba">
                <button type="submit" class="boton">Probar la llamada</button>
            </form>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('¿Desconectar Telegram? Dejarás de recibir los avisos.');">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="telegram_desconectar">
                <button type="submit" class="boton boton-peligro">Desconectar Telegram</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($ultimos_avisos): ?>
    <details class="ultimos-avisos">
        <summary>Últimos avisos enviados</summary>
        <ul class="lista-filas">
        <?php foreach ($ultimos_avisos as $aviso): ?>
            <li>
                <div class="fila-principal">
                    <span class="fila-titulo"><?= $aviso['canal'] === 'llamada' ? 'Llamada' : 'Mensaje' ?> · <?= e(date('d/m H:i', (int) $aviso['ts'])) ?></span>
                    <span class="tenue"><?= e(mb_strimwidth(strip_tags($aviso['texto']), 0, 90, '…')) ?></span>
                    <?php if ($aviso['error']): ?><span class="ayuda"><?= e($aviso['error']) ?></span><?php endif; ?>
                </div>
                <span class="insignia insignia-<?= e($aviso['estado']) ?>"><?= ['pendiente' => 'En cola', 'enviada' => 'Enviado', 'fallida' => 'No enviado'][$aviso['estado']] ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
    </details>
    <?php endif; ?>
</section>
<?php
$scripts_perfil = ['js/passkey.js'];
if ($enlace_tg) {
    array_unshift($scripts_perfil, 'vendor/qrcode.js', 'js/qr.js');
}
pie($scripts_perfil);
