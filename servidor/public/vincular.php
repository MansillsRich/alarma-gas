<?php
// =====================================================================
//  vincular.php - Agregar un equipo a un hogar con el código de su caja
//
//  Dos formas de llegar:
//   - Escaneando el QR de la etiqueta: abre vincular.php?codigo=AB12-CD34
//     (si no hay sesión, pasa por login o registro y vuelve aquí).
//   - Escribiendo el código a mano.
//  Si la cuenta todavía no tiene hogares, se crea uno en el mismo paso.
//  Si el equipo ya pertenece a un hogar ajeno, la persona puede pedir
//  unirse a ese hogar como familiar: el titular aprueba en hogar.php.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../avisos.php';

$usuario = exigir_sesion();
$errores = [];
$aviso_codigo = null;       // estado del código leído del QR
$solicitud = null;          // hogar al que puede pedir unirse (equipo ya vinculado)

// Datos del hogar de un equipo ya vinculado, para ofrecer la solicitud de unirse
function datos_solicitud($bd, $usuario_id, $hogar_id, $codigo)
{
    $fila = consultar_fila(
        $bd,
        'SELECT h.id, h.nombre,
                (SELECT COUNT(*) FROM miembros_hogar WHERE hogar_id = h.id)
                + (SELECT COUNT(*) FROM invitaciones_hogar WHERE hogar_id = h.id AND estado = \'pendiente\' AND expira_en > NOW()) AS miembros,
                (SELECT COUNT(*) FROM solicitudes_hogar WHERE hogar_id = h.id AND usuario_id = ?) AS pendiente
         FROM hogares h WHERE h.id = ?',
        'ii',
        [$usuario_id, $hogar_id]
    );
    if (!$fila) {
        return null;
    }
    $fila['codigo'] = formato_codigo($codigo);
    $fila['lleno'] = (int) $fila['miembros'] >= MAX_MIEMBROS_HOGAR;
    $fila['pendiente'] = (int) $fila['pendiente'] > 0;
    return $fila;
}

try {
    $bd = conectar_bd();
    $hogares = consultar_todas(
        $bd,
        'SELECT h.id, h.nombre FROM hogares h JOIN miembros_hogar m ON m.hogar_id = h.id
         WHERE m.usuario_id = ? AND m.rol = \'titular\' ORDER BY h.nombre',
        'i',
        [$usuario['id']]
    );

    $desde_qr = !es_post() && isset($_GET['codigo']);
    $codigo_texto = es_post() ? texto_formulario('codigo', 20) : mb_substr(trim((string) ($_GET['codigo'] ?? '')), 0, 20);
    $hogar_elegido = (string) ($_POST['hogar'] ?? $_GET['hogar'] ?? ($hogares ? $hogares[0]['id'] : 'nuevo'));
    $hogar_nuevo = texto_formulario('hogar_nuevo', 80);
    $nombre = texto_formulario('nombre', 60);

    $bloqueado = ($desde_qr || es_post()) && vinculacion_bloqueada($bd, $usuario['id']);
    $mensaje_bloqueo = 'Escribiste demasiados códigos que no existen. Espera ' . MINUTOS_BLOQUEO
        . ' minutos y revisa bien la etiqueta de la caja antes de volver a intentarlo.';

    // Al llegar desde el QR se revisa el código de inmediato, antes de llenar el resto
    if ($desde_qr && $bloqueado) {
        $errores[] = $mensaje_bloqueo;
    } elseif ($desde_qr) {
        $codigo = normalizar_codigo($codigo_texto);
        $equipo = strlen($codigo) === 8
            ? consultar_fila(
                $bd,
                'SELECT d.id, d.hogar_id, h.nombre AS hogar_nombre,
                        (SELECT rol FROM miembros_hogar WHERE hogar_id = d.hogar_id AND usuario_id = ?) AS mi_rol
                 FROM dispositivos d LEFT JOIN hogares h ON h.id = d.hogar_id WHERE d.codigo_vinculacion = ?',
                'is',
                [$usuario['id'], $codigo]
            )
            : null;
        if (!$equipo) {
            if (strlen($codigo) === 8) {
                registrar_vinculacion_fallida($bd, $usuario['id']);
            }
            $errores[] = 'Ese código QR no corresponde a ningún equipo. Revisa que sea la etiqueta del detector o escribe el código a mano.';
        } elseif ($equipo['hogar_id'] !== null && $equipo['mi_rol'] !== null) {
            avisar('info', 'Este equipo ya está en tu hogar "' . $equipo['hogar_nombre'] . '".');
            redirigir('dispositivo.php?id=' . (int) $equipo['id']);
        } elseif ($equipo['hogar_id'] !== null) {
            $solicitud = datos_solicitud($bd, $usuario['id'], (int) $equipo['hogar_id'], $codigo);
        } else {
            $aviso_codigo = formato_codigo($codigo);
        }
    }

    // Pedir unirse al hogar de un equipo que ya está vinculado
    if (es_post() && ($_POST['accion'] ?? '') === 'solicitar') {
        verificar_csrf();
        $codigo = normalizar_codigo($codigo_texto);
        $equipo = strlen($codigo) === 8 && !$bloqueado
            ? consultar_fila($bd, 'SELECT hogar_id FROM dispositivos WHERE codigo_vinculacion = ?', 's', [$codigo])
            : null;
        if ($bloqueado) {
            $errores[] = $mensaje_bloqueo;
        } elseif (!$equipo || $equipo['hogar_id'] === null) {
            $errores[] = 'Ese equipo ya no pertenece a un hogar. Vuelve a escanear el código de la caja.';
        } else {
            $destino = (int) $equipo['hogar_id'];
            $solicitud = datos_solicitud($bd, $usuario['id'], $destino, $codigo);
            if (rol_en_hogar($bd, $usuario['id'], $destino) !== null) {
                redirigir('hogar.php?id=' . $destino);
            } elseif ($solicitud['pendiente']) {
                avisar('info', 'Ya enviaste tu solicitud. Te avisaremos cuando el titular la revise.');
                redirigir('panel.php');
            } elseif ($solicitud['lleno']) {
                $errores[] = 'Este hogar ya tiene el máximo de ' . MAX_MIEMBROS_HOGAR . ' personas.';
            } else {
                // INSERT IGNORE: si toca dos veces el botón, queda una sola solicitud
                $nuevas = consultar($bd, 'INSERT IGNORE INTO solicitudes_hogar (hogar_id, usuario_id) VALUES (?, ?)', 'ii', [$destino, $usuario['id']]);
                if ($nuevas === 1) {
                    $titulares = consultar_todas(
                        $bd,
                        'SELECT u.id FROM miembros_hogar m JOIN usuarios u ON u.id = m.usuario_id
                         WHERE m.hogar_id = ? AND m.rol = \'titular\' AND u.telegram_chat_id IS NOT NULL',
                        'i',
                        [$destino]
                    );
                    $enlace = url_base() !== '' ? "\n\nRevísala aquí: " . url_base() . '/hogar.php?id=' . $destino : '';
                    foreach ($titulares as $titular) {
                        encolar($bd, (int) $titular['id'], 'telegram', '👪 <b>Solicitud para unirse a ' . h($solicitud['nombre']) . '</b>' . "\n"
                            . h($usuario['nombre']) . ' (' . h($usuario['email']) . ') escaneó el código de un detector y pide ver este hogar. '
                            . 'Apruébala o recházala desde la página del hogar.' . $enlace);
                    }
                }
                avisar('exito', 'Enviamos tu solicitud al titular de "' . $solicitud['nombre'] . '". Cuando la apruebe, verás el hogar en esta página.');
                redirigir('panel.php');
            }
        }
    } elseif (es_post()) {
        verificar_csrf();
        if ($bloqueado) {
            $errores[] = $mensaje_bloqueo;
        }
        $codigo = normalizar_codigo($codigo_texto);
        $crear_hogar = $hogar_elegido === 'nuevo';

        if ($crear_hogar) {
            if (mb_strlen($hogar_nuevo) < 2) {
                $errores[] = 'Ponle un nombre al hogar, por ejemplo "Casa de mamá".';
            }
        } elseif (rol_en_hogar($bd, $usuario['id'], (int) $hogar_elegido) !== 'titular') {
            $errores[] = 'Elige uno de tus hogares.';
        }
        if (strlen($codigo) !== 8) {
            $errores[] = 'El código tiene 8 letras y números, por ejemplo AB12-CD34.';
        }
        if (mb_strlen($nombre) < 2) {
            $errores[] = 'Ponle un nombre al equipo, por ejemplo "Cocina".';
        }

        if (!$errores) {
            $equipo = consultar_fila($bd, 'SELECT id, hogar_id FROM dispositivos WHERE codigo_vinculacion = ?', 's', [$codigo]);
            if (!$equipo) {
                registrar_vinculacion_fallida($bd, $usuario['id']);
                $errores[] = 'No encontramos un equipo con ese código. Revisa la etiqueta de la caja.';
            } elseif ($equipo['hogar_id'] !== null && rol_en_hogar($bd, $usuario['id'], (int) $equipo['hogar_id']) !== null) {
                $errores[] = 'Ese equipo ya está en uno de tus hogares.';
            } elseif ($equipo['hogar_id'] !== null) {
                // Es de otro hogar: se ofrece pedir unirse a él
                $solicitud = datos_solicitud($bd, $usuario['id'], (int) $equipo['hogar_id'], $codigo);
            } else {
                // Crear el hogar (si hace falta) y vincular van juntos: o se hacen ambos o ninguno
                mysqli_begin_transaction($bd);
                if ($crear_hogar) {
                    consultar($bd, 'INSERT INTO hogares (nombre) VALUES (?)', 's', [$hogar_nuevo]);
                    $destino = (int) mysqli_insert_id($bd);
                    consultar($bd, 'INSERT INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'titular\')', 'ii', [$destino, $usuario['id']]);
                } else {
                    $destino = (int) $hogar_elegido;
                }
                // La condición "hogar_id IS NULL" evita que dos personas lo vinculen al mismo tiempo
                $vinculados = consultar(
                    $bd,
                    'UPDATE dispositivos SET hogar_id = ?, nombre = ?, vinculado_en = NOW(), desconectado = 0 WHERE id = ? AND hogar_id IS NULL',
                    'isi',
                    [$destino, $nombre, $equipo['id']]
                );
                if ($vinculados === 1) {
                    mysqli_commit($bd);
                    avisar('exito', 'Vinculaste "' . $nombre . '". Cuando el equipo esté encendido y con WiFi, verás sus datos aquí.'
                        . ($crear_hogar ? ' Completa los datos del hogar (dirección, persona y teléfono) desde la página del hogar.' : ''));
                    redirigir('dispositivo.php?id=' . (int) $equipo['id']);
                }
                mysqli_rollback($bd);
                $errores[] = 'Ese equipo acaba de ser vinculado por otra cuenta.';
            }
        }
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('vincular', $error);
    http_response_code(500);
    exit('No se pudo vincular el equipo por un problema del servidor. Inténtalo en unos minutos.');
}

encabezado($solicitud ? 'Unirse a un hogar' : 'Agregar equipo', $usuario, 'panel');
?>
<?php if ($solicitud): ?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a></p>
    <h1>Unirse a "<?= e($solicitud['nombre']) ?>"</h1>
    <p class="subtitulo">Este detector ya está registrado en un hogar. Puedes pedir unirte como familiar.</p>
</header>
<section class="tarjeta tarjeta-angosta">
    <?php errores_formulario($errores); ?>
    <?php if ($solicitud['pendiente']): ?>
    <p>Ya enviaste tu solicitud. Cuando el titular la apruebe, verás este hogar en <a href="panel.php">Mis hogares</a>.</p>
    <?php elseif ($solicitud['lleno']): ?>
    <p>Este hogar ya tiene el máximo de <?= MAX_MIEMBROS_HOGAR ?> personas. Pídele al titular que libere un cupo y vuelve a escanear el código.</p>
    <?php else: ?>
    <p>El titular del hogar recibirá tu solicitud con tu nombre y correo. Cuando la apruebe, podrás ver el estado de sus detectores y recibirás las alertas de gas.</p>
    <form method="post" class="formulario">
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="solicitar">
        <input type="hidden" name="codigo" value="<?= e($solicitud['codigo']) ?>">
        <button type="submit" class="boton boton-principal">Pedir unirme a este hogar</button>
    </form>
    <?php endif; ?>
    <p class="ayuda">¿Este detector es tuyo y nadie lo registró a tu nombre? Escríbenos desde <a href="soporte.php">Soporte</a>.</p>
</section>
<?php pie(); exit; endif; ?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a></p>
    <h1>Agregar equipo</h1>
    <p class="subtitulo"><?= $aviso_codigo ? 'Leímos el código de tu caja. Solo falta elegir dónde está instalado.' : 'Escanea el QR de la etiqueta que viene en la caja o escribe su código.' ?></p>
</header>
<section class="tarjeta tarjeta-angosta">
    <?php errores_formulario($errores); ?>
    <?php if ($aviso_codigo): ?>
    <div class="aviso-qr">
        <svg class="icono" aria-hidden="true"><use href="#i-ok"></use></svg>
        <div>
            <p>Código de la caja</p>
            <p class="codigo-leido"><?= e($aviso_codigo) ?></p>
        </div>
    </div>
    <?php elseif (!es_post()): ?>
    <p class="ayuda ayuda-qr">¿Tienes la caja a mano? Abre la cámara del celular, apunta al código QR de la etiqueta y toca el enlace que aparece: esta página se abrirá con el código ya escrito.</p>
    <?php endif; ?>

    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <?php if ($aviso_codigo): ?>
        <input type="hidden" name="codigo" value="<?= e($aviso_codigo) ?>">
        <?php else: ?>
        <label for="codigo">Código de vinculación</label>
        <input id="codigo" name="codigo" class="entrada-codigo" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="AB12-CD34" value="<?= e($codigo_texto) ?>">
        <?php endif; ?>

        <?php if ($hogares): ?>
        <label for="hogar">Hogar</label>
        <select id="hogar" name="hogar">
            <?php foreach ($hogares as $hogar): ?>
            <option value="<?= (int) $hogar['id'] ?>"<?= (string) $hogar['id'] === $hogar_elegido ? ' selected' : '' ?>><?= e($hogar['nombre']) ?></option>
            <?php endforeach; ?>
            <option value="nuevo"<?= $hogar_elegido === 'nuevo' ? ' selected' : '' ?>>+ Crear un hogar nuevo</option>
        </select>
        <div id="campo-hogar-nuevo" class="campo-condicional">
            <label for="hogar_nuevo">Nombre del hogar nuevo</label>
            <input id="hogar_nuevo" name="hogar_nuevo" maxlength="80" placeholder="Casa de mamá" value="<?= e($hogar_nuevo) ?>">
        </div>
        <?php else: ?>
        <input type="hidden" name="hogar" value="nuevo">
        <label for="hogar_nuevo">Nombre de tu hogar</label>
        <input id="hogar_nuevo" name="hogar_nuevo" maxlength="80" required placeholder="Casa de mamá" value="<?= e($hogar_nuevo) ?>">
        <p class="ayuda">El lugar donde está el detector. Después podrás invitar a tu familia.</p>
        <?php endif; ?>

        <label for="nombre">¿Dónde está instalado?</label>
        <input id="nombre" name="nombre" required maxlength="60" placeholder="Cocina" value="<?= e($nombre) ?>">
        <button type="submit" class="boton boton-principal">Agregar equipo</button>
    </form>
</section>
<?php
pie($hogares ? ['js/vincular.js'] : []);
