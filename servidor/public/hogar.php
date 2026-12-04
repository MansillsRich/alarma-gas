<?php
// =====================================================================
//  hogar.php - Crear un hogar, o ver y administrar uno existente
//  Sin ?id: formulario para crear.  Con ?id: datos, equipos y familiares.
//  Solo el titular puede editar; un familiar solo ve y puede salir.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../avisos.php';
require_once __DIR__ . '/../familia.php';

$usuario = exigir_sesion();
$hogar_id = (int) ($_GET['id'] ?? 0);
$errores = [];
$errores_invitar = [];
$datos_formulario = null;

// Campos del formulario de datos del hogar
function leer_datos_hogar(&$errores)
{
    $datos = [
        'nombre'           => texto_formulario('nombre', 80),
        'direccion'        => texto_formulario('direccion', 160),
        'persona_nombre'   => texto_formulario('persona_nombre', 80),
        'persona_telefono' => texto_formulario('persona_telefono', 30),
        'notas'            => mb_substr(trim((string) ($_POST['notas'] ?? '')), 0, 500),
    ];
    if (mb_strlen($datos['nombre']) < 2) {
        $errores[] = 'Ponle un nombre al hogar, por ejemplo "Casa de mamá".';
    }
    if (!telefono_valido($datos['persona_telefono'])) {
        $errores[] = 'El teléfono solo puede tener números, espacios y el signo +.';
    }
    return $datos;
}

try {
    $bd = conectar_bd();

    // ------------------------------------------------------------------
    //  Crear hogar
    // ------------------------------------------------------------------
    if ($hogar_id === 0) {
        $datos = ['nombre' => '', 'direccion' => '', 'persona_nombre' => '', 'persona_telefono' => '', 'notas' => ''];
        if (es_post()) {
            verificar_csrf();
            $datos = leer_datos_hogar($errores);
            if (!$errores) {
                mysqli_begin_transaction($bd);
                consultar(
                    $bd,
                    'INSERT INTO hogares (nombre, direccion, persona_nombre, persona_telefono, notas)
                     VALUES (?, NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'))',
                    'sssss',
                    [$datos['nombre'], $datos['direccion'], $datos['persona_nombre'], $datos['persona_telefono'], $datos['notas']]
                );
                $nuevo_id = (int) mysqli_insert_id($bd);
                consultar($bd, 'INSERT INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'titular\')', 'ii', [$nuevo_id, $usuario['id']]);
                mysqli_commit($bd);
                avisar('exito', 'Creaste el hogar "' . $datos['nombre'] . '". Ahora agrega el detector con el código de su caja.');
                redirigir('vincular.php?hogar=' . $nuevo_id);
            }
        }

        encabezado('Nuevo hogar', $usuario, 'panel');
        ?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a></p>
    <h1>Nuevo hogar</h1>
    <p class="subtitulo">El lugar donde está instalado el detector. Podrás invitar a tu familia después.</p>
</header>
<section class="tarjeta tarjeta-angosta">
    <?php errores_formulario($errores); ?>
    <?php formulario_hogar($datos, 'crear', 'Crear hogar'); ?>
</section>
        <?php
        pie();
        exit;
    }

    // ------------------------------------------------------------------
    //  Hogar existente: comprobar que el usuario pertenece a él
    // ------------------------------------------------------------------
    $rol = rol_en_hogar($bd, $usuario['id'], $hogar_id);
    if ($rol === null) {
        http_response_code(404);
        encabezado('Hogar no encontrado', $usuario, 'panel');
        echo '<section class="vacio-grande"><h1>Hogar no encontrado</h1><p>No existe o no tienes acceso a él.</p><a class="boton" href="panel.php">Volver a mis hogares</a></section>';
        pie();
        exit;
    }
    $es_titular = $rol === 'titular';

    if (es_post()) {
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';

        // Acciones permitidas a un familiar
        if ($accion === 'salir' && !$es_titular) {
            consultar($bd, 'DELETE FROM miembros_hogar WHERE hogar_id = ? AND usuario_id = ?', 'ii', [$hogar_id, $usuario['id']]);
            registrar_actividad($bd, $hogar_id, $usuario['id'], 'familiar_salio', $usuario['nombre'] . ' salió del hogar');
            avisar('exito', 'Saliste del hogar.');
            redirigir('panel.php');
        }

        if (!$es_titular) {
            http_response_code(403);
            exit('Solo el titular del hogar puede hacer cambios.');
        }

        if ($accion === 'editar') {
            $datos_formulario = leer_datos_hogar($errores);
            $datos = $datos_formulario;
            if (!$errores) {
                consultar(
                    $bd,
                    'UPDATE hogares SET nombre = ?, direccion = NULLIF(?, \'\'), persona_nombre = NULLIF(?, \'\'),
                            persona_telefono = NULLIF(?, \'\'), notas = NULLIF(?, \'\')
                     WHERE id = ?',
                    'sssssi',
                    [$datos['nombre'], $datos['direccion'], $datos['persona_nombre'], $datos['persona_telefono'], $datos['notas'], $hogar_id]
                );
                registrar_actividad($bd, $hogar_id, $usuario['id'], 'hogar_editado', 'Datos del hogar');
                avisar('exito', 'Guardamos los datos del hogar.');
                redirigir('hogar.php?id=' . $hogar_id);
            }
        } elseif ($accion === 'invitar') {
            // Invitación por correo a una cuenta existente: la persona la acepta desde su panel
            $email = mb_strtolower(texto_formulario('email', 190));
            $invitado = consultar_fila($bd, 'SELECT id, nombre FROM usuarios WHERE email = ?', 's', [$email]);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errores_invitar[] = 'Escribe un correo válido.';
            } elseif (!$invitado) {
                $errores_invitar[] = 'No hay una cuenta con ese correo. Comparte una invitación con QR: podrá crear su cuenta al escanearla.';
            } elseif (rol_en_hogar($bd, (int) $invitado['id'], $hogar_id) !== null) {
                $errores_invitar[] = $invitado['nombre'] . ' ya es parte de este hogar.';
            } elseif (consultar_fila($bd, 'SELECT id FROM invitaciones_hogar WHERE hogar_id = ? AND para_usuario_id = ? AND estado = \'pendiente\' AND expira_en > NOW()', 'ii', [$hogar_id, $invitado['id']])) {
                $errores_invitar[] = $invitado['nombre'] . ' ya tiene una invitación pendiente.';
            } elseif (cupos_familia($bd, $hogar_id)['libres'] === 0) {
                $errores_invitar[] = 'No quedan lugares: el hogar admite ' . MAX_FAMILIARES . ' familiares, contando las invitaciones pendientes. Revoca una o quita a alguien.';
            } else {
                crear_invitacion_cuenta($bd, $hogar_id, $usuario['id'], (int) $invitado['id'], $invitado['nombre']);
                avisar('exito', 'Invitaste a ' . $invitado['nombre'] . '. Verá la invitación en su panel y tiene ' . DIAS_INVITACION . ' días para aceptarla.');
                redirigir('hogar.php?id=' . $hogar_id . '#familia');
            }
        } elseif ($accion === 'invitar_qr') {
            if (cupos_familia($bd, $hogar_id)['libres'] === 0) {
                $errores_invitar[] = 'No quedan lugares: el hogar admite ' . MAX_FAMILIARES . ' familiares, contando las invitaciones pendientes. Revoca una o quita a alguien.';
            } else {
                $nota = texto_formulario('nota', 80);
                $token = crear_invitacion_qr($bd, $hogar_id, $usuario['id'], $nota);
                // El token no se guarda en la base de datos: se muestra una sola vez
                $_SESSION['qr_nuevo'] = ['hogar' => $hogar_id, 'token' => $token, 'nota' => $nota];
                redirigir('hogar.php?id=' . $hogar_id . '#invitacion-nueva');
            }
        } elseif ($accion === 'revocar_invitacion') {
            if (revocar_invitacion($bd, (int) ($_POST['invitacion_id'] ?? 0), $hogar_id, $usuario['id'])) {
                avisar('exito', 'Anulaste la invitación. Su QR ya no sirve.');
            }
            redirigir('hogar.php?id=' . $hogar_id . '#familia');
        } elseif ($accion === 'quitar') {
            $otro = (int) ($_POST['usuario_id'] ?? 0);
            $quitado = consultar_fila($bd, 'SELECT nombre FROM usuarios WHERE id = ?', 'i', [$otro]);
            $quitados = consultar($bd, 'DELETE FROM miembros_hogar WHERE hogar_id = ? AND usuario_id = ? AND rol = \'familiar\'', 'ii', [$hogar_id, $otro]);
            if ($quitados === 1) {
                registrar_actividad($bd, $hogar_id, $usuario['id'], 'familiar_quitado', ($quitado['nombre'] ?? 'Una cuenta') . ' fue quitado del hogar');
            }
            avisar('exito', 'Quitaste a esa persona del hogar.');
            redirigir('hogar.php?id=' . $hogar_id . '#familia');
        } elseif ($accion === 'renombrar') {
            $dispositivo_id = (int) ($_POST['dispositivo_id'] ?? 0);
            $nombre = texto_formulario('nombre_equipo', 60);
            if (mb_strlen($nombre) < 2) {
                avisar('error', 'El nombre del equipo debe tener al menos 2 letras.');
            } else {
                consultar($bd, 'UPDATE dispositivos SET nombre = ? WHERE id = ? AND hogar_id = ?', 'sii', [$nombre, $dispositivo_id, $hogar_id]);
                avisar('exito', 'Cambiaste el nombre del equipo.');
            }
            redirigir(($_POST['volver'] ?? '') === 'equipo' ? 'dispositivo.php?id=' . $dispositivo_id : 'hogar.php?id=' . $hogar_id);
        } elseif ($accion === 'desvincular') {
            $dispositivo_id = (int) ($_POST['dispositivo_id'] ?? 0);
            $codigo_nuevo = liberar_equipo($bd, $dispositivo_id, $hogar_id);
            if ($codigo_nuevo !== null) {
                avisar('exito', 'Desvinculaste el equipo. Su código de vinculación nuevo es ' . formato_codigo($codigo_nuevo)
                    . ': anótalo y entrégaselo a quien lo vaya a usar. El código y el QR de la caja ya no sirven.');
            }
            redirigir('hogar.php?id=' . $hogar_id);
        } elseif ($accion === 'eliminar') {
            if (($_POST['confirmar'] ?? '') !== 'si') {
                avisar('error', 'Marca la casilla de confirmación para eliminar el hogar.');
                redirigir('hogar.php?id=' . $hogar_id);
            }
            $hogar_nombre_previo = consultar_fila($bd, 'SELECT nombre FROM hogares WHERE id = ?', 'i', [$hogar_id])['nombre'] ?? null;
            mysqli_begin_transaction($bd);
            $codigos = [];
            foreach (consultar_todas($bd, 'SELECT id, nombre FROM dispositivos WHERE hogar_id = ? ORDER BY nombre, id', 'i', [$hogar_id]) as $equipo_hogar) {
                $codigo_nuevo = liberar_equipo($bd, (int) $equipo_hogar['id'], $hogar_id);
                if ($codigo_nuevo !== null) {
                    $codigos[] = $equipo_hogar['nombre'] . ': ' . formato_codigo($codigo_nuevo);
                }
            }
            consultar($bd, 'DELETE FROM hogares WHERE id = ?', 'i', [$hogar_id]);
            registrar_actividad($bd, $hogar_id, $usuario['id'], 'hogar_eliminado', $hogar_nombre_previo ?? null);
            mysqli_commit($bd);
            avisar('exito', 'Eliminaste el hogar.' . ($codigos
                ? ' Sus equipos quedaron libres con códigos de vinculación nuevos (los de la caja ya no sirven). Anótalos: ' . implode(' · ', $codigos) . '.'
                : ''));
            redirigir('panel.php');
        }
    }

    $hogar = consultar_fila($bd, 'SELECT * FROM hogares WHERE id = ?', 'i', [$hogar_id]);
    $equipos = consultar_todas(
        $bd,
        'SELECT id, serial, nombre, UNIX_TIMESTAMP(ultima_conexion) AS ultima_ts FROM dispositivos WHERE hogar_id = ? ORDER BY nombre, id',
        'i',
        [$hogar_id]
    );
    $miembros = consultar_todas(
        $bd,
        'SELECT u.id, u.nombre, u.email, u.telefono, u.aviso_llamada, m.rol, u.telegram_chat_id IS NOT NULL AS con_telegram
         FROM miembros_hogar m JOIN usuarios u ON u.id = m.usuario_id
         WHERE m.hogar_id = ? ORDER BY m.rol DESC, u.nombre',
        'i',
        [$hogar_id]
    );
    $invitaciones = $es_titular ? invitaciones_del_hogar($bd, $hogar_id) : [];
    $cupos = cupos_familia($bd, $hogar_id);
    $qr_nuevo = null;
    if ($es_titular && ($_SESSION['qr_nuevo']['hogar'] ?? null) === $hogar_id) {
        $qr_nuevo = $_SESSION['qr_nuevo'];
        $qr_nuevo['enlace'] = url_base(true) . '/invitacion.php?t=' . $qr_nuevo['token'];
    }
    unset($_SESSION['qr_nuevo']);
    $ahora = (int) mysqli_fetch_row(mysqli_query($bd, 'SELECT UNIX_TIMESTAMP()'))[0];
} catch (mysqli_sql_exception $error) {
    registrar_error('hogar', $error);
    http_response_code(500);
    exit('No se pudo cargar el hogar. Inténtalo en unos minutos.');
}

// Si el formulario tuvo errores, se muestra lo que escribió la persona
$datos = $datos_formulario ?? $hogar;

encabezado($hogar['nombre'], $usuario, 'panel');
?>
<header class="pagina-cabecera">
    <p class="migas"><a href="panel.php">Mis hogares</a></p>
    <h1><?= e($hogar['nombre']) ?></h1>
    <p class="subtitulo"><?= $es_titular ? 'Eres titular de este hogar.' : 'Eres familiar: puedes ver el estado, pero no hacer cambios.' ?></p>
</header>

<div class="columnas">
    <section class="tarjeta">
        <h2>Datos del hogar</h2>
        <?php if ($es_titular): ?>
            <?php errores_formulario($errores); ?>
            <?php formulario_hogar($datos, 'editar', 'Guardar cambios'); ?>
        <?php else: ?>
            <dl class="ficha">
                <div><dt>Dirección</dt><dd><?= e($hogar['direccion'] ?: 'Sin dirección') ?></dd></div>
                <div><dt>Persona que vive aquí</dt><dd><?= e($hogar['persona_nombre'] ?: 'Sin nombre') ?></dd></div>
                <?php if ($hogar['persona_telefono']): ?>
                <div><dt>Teléfono</dt><dd><a href="<?= e(enlace_telefono($hogar['persona_telefono'])) ?>"><?= e($hogar['persona_telefono']) ?></a></dd></div>
                <?php endif; ?>
                <?php if ($hogar['notas']): ?>
                <div><dt>Notas</dt><dd><?= nl2br(e($hogar['notas'])) ?></dd></div>
                <?php endif; ?>
            </dl>
        <?php endif; ?>
    </section>

    <div class="pila">
        <section class="tarjeta">
            <div class="tarjeta-cabecera">
                <h2>Equipos</h2>
                <?php if ($es_titular): ?><a class="enlace" href="vincular.php?hogar=<?= $hogar_id ?>">Agregar equipo</a><?php endif; ?>
            </div>
            <?php if (!$equipos): ?>
                <p class="tenue">Este hogar todavía no tiene equipos.</p>
            <?php endif; ?>
            <ul class="lista-filas">
            <?php foreach ($equipos as $equipo): ?>
                <li>
                    <div class="fila-principal">
                        <a href="dispositivo.php?id=<?= (int) $equipo['id'] ?>" class="fila-titulo"><?= e($equipo['nombre']) ?></a>
                        <span class="tenue">
                            <?= e($equipo['serial']) ?> ·
                            <?= $equipo['ultima_ts'] === null ? 'nunca se ha conectado' : 'último dato ' . e(date('d/m H:i', (int) $equipo['ultima_ts'])) ?>
                        </span>
                    </div>
                    <?php if ($es_titular): ?>
                    <form method="post" onsubmit="return confirm('¿Desvincular este equipo? Este hogar dejará de ver sus datos y el equipo quedará libre con un código de vinculación nuevo, que verás al confirmar.');">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="desvincular">
                        <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
                        <button type="submit" class="boton boton-peligro boton-chico">Desvincular</button>
                    </form>
                    <details class="fila-acciones">
                        <summary>Cambiar nombre</summary>
                        <form method="post" class="formulario formulario-linea">
                            <?= campo_csrf() ?>
                            <input type="hidden" name="accion" value="renombrar">
                            <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
                            <label for="nombre-<?= (int) $equipo['id'] ?>">Nombre</label>
                            <input id="nombre-<?= (int) $equipo['id'] ?>" name="nombre_equipo" maxlength="60" value="<?= e($equipo['nombre']) ?>">
                            <button type="submit" class="boton">Guardar nombre</button>
                        </form>
                    </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>

        <section class="tarjeta" id="familia">
            <h2>Familia</h2>
            <ul class="lista-filas">
            <?php foreach ($miembros as $miembro):
                $canales_miembro = [];
                if ((int) $miembro['con_telegram'] === 1) {
                    $canales_miembro[] = 'Telegram conectado';
                }
                $tel_miembro = normalizar_telefono_e164($miembro['telefono']);
                if (twilio_configurado() && (int) $miembro['aviso_llamada'] === 1 && $tel_miembro !== '') {
                    $canales_miembro[] = 'Llamada activa (' . ($es_titular || (int) $miembro['id'] === $usuario['id'] ? $tel_miembro : 'teléfono configurado') . ')';
                }
            ?>
                <li>
                    <div class="fila-principal">
                        <span class="fila-titulo"><?= e($miembro['nombre']) ?><?= (int) $miembro['id'] === $usuario['id'] ? ' (tú)' : '' ?></span>
                        <span class="tenue"><?= $miembro['rol'] === 'titular' ? 'Titular' : 'Familiar' ?><?= $es_titular ? ' · ' . e($miembro['email']) : '' ?></span>
                        <span class="tenue"><?= $canales_miembro ? e(implode(' · ', $canales_miembro)) : 'Sin avisos configurados' ?></span>
                    </div>
                    <?php if ($es_titular && $miembro['rol'] === 'familiar'): ?>
                    <form method="post" onsubmit="return confirm('¿Quitar a esta persona del hogar?');">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="quitar">
                        <input type="hidden" name="usuario_id" value="<?= (int) $miembro['id'] ?>">
                        <button type="submit" class="enlace-boton">Quitar</button>
                    </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>

            <?php if ($es_titular): ?>
            <h3 id="invitar">Invitar familiar</h3>
            <p class="tenue">
                <?= (int) $cupos['familiares'] ?> de <?= (int) MAX_FAMILIARES ?> familiares<?= $cupos['pendientes'] ? ' · ' . (int) $cupos['pendientes'] . ' invitación(es) pendiente(s)' : '' ?>.
                Cada invitación sirve para una persona, vence en <?= (int) DIAS_INVITACION ?> días y podrá ver el estado del hogar, sin hacer cambios.
            </p>
            <?php errores_formulario($errores_invitar); ?>

            <?php if ($qr_nuevo): ?>
            <div class="invitacion-nueva" id="invitacion-nueva">
                <p><strong>Invitación familiar<?= $qr_nuevo['nota'] !== '' ? ' · ' . e($qr_nuevo['nota']) : '' ?></strong></p>
                <div class="qr" data-qr="<?= e($qr_nuevo['enlace']) ?>" data-qr-titulo="QR de invitación familiar"></div>
                <p class="ayuda">Muéstralo o envía una captura a tu familiar. Este QR <strong>se muestra solo ahora</strong>: si lo pierdes, anula la invitación y crea otra. No sirve para agregar detectores.</p>
                <label for="enlace-invitacion">O comparte el enlace</label>
                <input id="enlace-invitacion" readonly value="<?= e($qr_nuevo['enlace']) ?>">
            </div>
            <?php endif; ?>

            <?php if ($cupos['libres'] > 0): ?>
            <form method="post" class="formulario formulario-linea" novalidate>
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="invitar_qr">
                <label for="nota">Para quién <span class="opcional">(opcional, solo lo ves tú)</span></label>
                <input id="nota" name="nota" maxlength="80" placeholder="Pedro">
                <button type="submit" class="boton boton-principal">Crear QR de invitación</button>
            </form>
            <form method="post" class="formulario formulario-linea" novalidate>
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="invitar">
                <label for="email">O invita al correo de una cuenta existente</label>
                <input id="email" name="email" type="email" maxlength="190" required>
                <button type="submit" class="boton">Invitar</button>
            </form>
            <?php else: ?>
            <p class="aviso">No quedan lugares. Anula una invitación pendiente o quita a un familiar para invitar a otra persona.</p>
            <?php endif; ?>

            <?php if ($invitaciones): ?>
            <h3>Invitaciones</h3>
            <ul class="lista-filas lista-invitaciones">
            <?php foreach ($invitaciones as $inv):
                $estado_inv = estado_invitacion($inv);
                $insignia = ['pendiente' => 'aviso', 'aceptada' => 'ok', 'vencida' => 'neutra', 'revocada' => 'fallida', 'rechazada' => 'neutra'][$estado_inv];
            ?>
                <li>
                    <div class="fila-principal">
                        <span class="fila-titulo">
                            <?= $inv['por_qr'] ? 'QR' . ($inv['nota'] ? ' · ' . e($inv['nota']) : '') : 'Correo · ' . e($inv['para_nombre'] ?? 'cuenta eliminada') ?>
                            <span class="insignia insignia-<?= $insignia ?>"><?= e(ucfirst($estado_inv)) ?></span>
                        </span>
                        <span class="tenue">
                            Creada el <?= e(date('d/m H:i', (int) $inv['creada_ts'])) ?>
                            <?php if ($estado_inv === 'pendiente'): ?> · vence el <?= e(date('d/m H:i', (int) $inv['expira_ts'])) ?><?php endif; ?>
                            <?php if ($estado_inv === 'aceptada' && $inv['aceptada_nombre']): ?> · la usó <?= e($inv['aceptada_nombre']) ?><?php endif; ?>
                        </span>
                    </div>
                    <?php if ($estado_inv === 'pendiente'): ?>
                    <form method="post" onsubmit="return confirm('¿Anular esta invitación? Su QR dejará de servir.');">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="accion" value="revocar_invitacion">
                        <input type="hidden" name="invitacion_id" value="<?= (int) $inv['id'] ?>">
                        <button type="submit" class="enlace-boton">Anular</button>
                    </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php else: ?>
            <form method="post" onsubmit="return confirm('¿Salir de este hogar? Dejarás de ver sus equipos.');">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="salir">
                <button type="submit" class="boton boton-peligro">Salir de este hogar</button>
            </form>
            <?php endif; ?>
        </section>

        <?php if ($es_titular): ?>
        <section class="tarjeta tarjeta-peligro">
            <h2>Eliminar hogar</h2>
            <p class="tenue">Se borran los datos del hogar y la lista de familiares. Los equipos quedan libres con códigos de vinculación nuevos, que verás al eliminarlo.</p>
            <form method="post" class="formulario">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="eliminar">
                <label class="casilla"><input type="checkbox" name="confirmar" value="si"> Entiendo que esto no se puede deshacer</label>
                <button type="submit" class="boton boton-peligro">Eliminar hogar</button>
            </form>
        </section>
        <?php endif; ?>
    </div>
</div>
<?php
pie(!empty($qr_nuevo) ? ['vendor/qrcode.js', 'js/qr.js'] : []);

// ----------------------------------------------------------------------
function formulario_hogar($datos, $accion, $texto_boton)
{
    ?>
    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <input type="hidden" name="accion" value="<?= e($accion) ?>">
        <label for="nombre">Nombre del hogar</label>
        <input id="nombre" name="nombre" required maxlength="80" value="<?= e($datos['nombre']) ?>" placeholder="Casa de mamá">
        <label for="direccion">Dirección <span class="opcional">(opcional)</span></label>
        <input id="direccion" name="direccion" maxlength="160" autocomplete="street-address" value="<?= e($datos['direccion']) ?>">
        <label for="persona_nombre">Persona que vive aquí <span class="opcional">(opcional)</span></label>
        <input id="persona_nombre" name="persona_nombre" maxlength="80" value="<?= e($datos['persona_nombre']) ?>" placeholder="Rosa Muñoz">
        <label for="persona_telefono">Su teléfono <span class="opcional">(opcional)</span></label>
        <input id="persona_telefono" name="persona_telefono" type="tel" maxlength="30" value="<?= e($datos['persona_telefono']) ?>" placeholder="+56 9 1234 5678">
        <p class="ayuda">Aparece como botón para llamar cuando el detector encuentra gas.</p>
        <label for="notas">Notas <span class="opcional">(opcional)</span></label>
        <textarea id="notas" name="notas" maxlength="500" rows="3" placeholder="Vecino con llave: Juan, casa 12"><?= e($datos['notas']) ?></textarea>
        <button type="submit" class="boton boton-principal"><?= e($texto_boton) ?></button>
    </form>
    <?php
}
