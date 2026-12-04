<?php
// =====================================================================
//  hogar.php - Crear un hogar, o ver y administrar uno existente
//  Sin ?id: formulario para crear.  Con ?id: datos, equipos y familiares.
//  Solo el titular puede editar; un familiar solo ve y puede salir.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../avisos.php';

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
    $hogar_nombre = (string) consultar_fila($bd, 'SELECT nombre FROM hogares WHERE id = ?', 'i', [$hogar_id])['nombre'];

    if (es_post()) {
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';

        // Acciones permitidas a un familiar
        if ($accion === 'salir' && !$es_titular) {
            consultar($bd, 'DELETE FROM miembros_hogar WHERE hogar_id = ? AND usuario_id = ?', 'ii', [$hogar_id, $usuario['id']]);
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
                avisar('exito', 'Guardamos los datos del hogar.');
                redirigir('hogar.php?id=' . $hogar_id);
            }
        } elseif ($accion === 'invitar') {
            $email = mb_strtolower(texto_formulario('email', 190));
            $invitado = consultar_fila($bd, 'SELECT id, nombre FROM usuarios WHERE email = ?', 's', [$email]);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errores_invitar[] = 'Escribe un correo válido.';
            } elseif (!$invitado) {
                $errores_invitar[] = 'No hay una cuenta con ese correo. Pídele que se registre y vuelve a agregarlo.';
            } elseif (rol_en_hogar($bd, (int) $invitado['id'], $hogar_id) !== null) {
                $errores_invitar[] = $invitado['nombre'] . ' ya es parte de este hogar.';
            } else {
                // Bloquear la fila del hogar evita que dos invitaciones simultáneas pasen el límite
                mysqli_begin_transaction($bd);
                consultar_fila($bd, 'SELECT id FROM hogares WHERE id = ? FOR UPDATE', 'i', [$hogar_id]);
                $cantidad = (int) consultar_fila($bd, 'SELECT COUNT(*) AS n FROM miembros_hogar WHERE hogar_id = ?', 'i', [$hogar_id])['n'];
                if ($cantidad >= MAX_MIEMBROS_HOGAR) {
                    mysqli_rollback($bd);
                    $errores_invitar[] = 'Este hogar ya tiene el máximo de ' . MAX_MIEMBROS_HOGAR . ' personas. Quita a alguien para agregar a otra.';
                } else {
                    consultar($bd, 'INSERT INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'familiar\')', 'ii', [$hogar_id, $invitado['id']]);
                    consultar($bd, 'DELETE FROM solicitudes_hogar WHERE hogar_id = ? AND usuario_id = ?', 'ii', [$hogar_id, $invitado['id']]);
                    mysqli_commit($bd);
                    avisar('exito', 'Agregaste a ' . $invitado['nombre'] . '. Ya puede ver este hogar desde su cuenta.');
                    redirigir('hogar.php?id=' . $hogar_id);
                }
            }
        } elseif ($accion === 'aprobar' || $accion === 'rechazar') {
            $solicitud_id = (int) ($_POST['solicitud_id'] ?? 0);
            mysqli_begin_transaction($bd);
            // Bloquear la fila del hogar evita que dos aprobaciones simultáneas pasen el límite
            consultar_fila($bd, 'SELECT id FROM hogares WHERE id = ? FOR UPDATE', 'i', [$hogar_id]);
            $pedido = consultar_fila(
                $bd,
                'SELECT s.usuario_id, u.nombre, u.telegram_chat_id FROM solicitudes_hogar s JOIN usuarios u ON u.id = s.usuario_id
                 WHERE s.id = ? AND s.hogar_id = ?',
                'ii',
                [$solicitud_id, $hogar_id]
            );
            if (!$pedido) {
                mysqli_rollback($bd);
                avisar('info', 'Esa solicitud ya fue revisada.');
                redirigir('hogar.php?id=' . $hogar_id);
            }
            $cantidad = (int) consultar_fila($bd, 'SELECT COUNT(*) AS n FROM miembros_hogar WHERE hogar_id = ?', 'i', [$hogar_id])['n'];
            if ($accion === 'aprobar' && $cantidad >= MAX_MIEMBROS_HOGAR) {
                mysqli_rollback($bd);
                avisar('error', 'Este hogar ya tiene el máximo de ' . MAX_MIEMBROS_HOGAR . ' personas. Quita a alguien para aprobar otra solicitud.');
                redirigir('hogar.php?id=' . $hogar_id);
            }
            consultar($bd, 'DELETE FROM solicitudes_hogar WHERE id = ?', 'i', [$solicitud_id]);
            if ($accion === 'aprobar') {
                consultar($bd, 'INSERT IGNORE INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'familiar\')', 'ii', [$hogar_id, $pedido['usuario_id']]);
            }
            if ($pedido['telegram_chat_id'] !== null) {
                encolar($bd, (int) $pedido['usuario_id'], 'telegram', $accion === 'aprobar'
                    ? '✅ Ya eres parte de <b>' . h($hogar_nombre) . '</b>. Desde ahora recibirás sus alertas de gas.'
                        . (url_base() !== '' ? "\n\n" . url_base() . '/hogar.php?id=' . $hogar_id : '')
                    : 'El titular de <b>' . h($hogar_nombre) . '</b> no aprobó tu solicitud para unirte.');
            }
            mysqli_commit($bd);
            avisar('exito', $accion === 'aprobar'
                ? 'Aprobaste a ' . $pedido['nombre'] . '. Ya puede ver este hogar desde su cuenta.'
                : 'Rechazaste la solicitud de ' . $pedido['nombre'] . '.');
            redirigir('hogar.php?id=' . $hogar_id);
        } elseif ($accion === 'quitar') {
            $otro = (int) ($_POST['usuario_id'] ?? 0);
            consultar($bd, 'DELETE FROM miembros_hogar WHERE hogar_id = ? AND usuario_id = ? AND rol = \'familiar\'', 'ii', [$hogar_id, $otro]);
            avisar('exito', 'Quitaste a esa persona del hogar.');
            redirigir('hogar.php?id=' . $hogar_id);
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
            mysqli_begin_transaction($bd);
            $codigos = [];
            foreach (consultar_todas($bd, 'SELECT id, nombre FROM dispositivos WHERE hogar_id = ? ORDER BY nombre, id', 'i', [$hogar_id]) as $equipo_hogar) {
                $codigo_nuevo = liberar_equipo($bd, (int) $equipo_hogar['id'], $hogar_id);
                if ($codigo_nuevo !== null) {
                    $codigos[] = $equipo_hogar['nombre'] . ': ' . formato_codigo($codigo_nuevo);
                }
            }
            consultar($bd, 'DELETE FROM hogares WHERE id = ?', 'i', [$hogar_id]);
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
    $solicitudes = $es_titular ? consultar_todas(
        $bd,
        'SELECT s.id, u.nombre, u.email, UNIX_TIMESTAMP(s.creado_en) AS creado_ts
         FROM solicitudes_hogar s JOIN usuarios u ON u.id = s.usuario_id
         WHERE s.hogar_id = ? ORDER BY s.creado_en',
        'i',
        [$hogar_id]
    ) : [];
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

        <section class="tarjeta">
            <h2>Familia</h2>
            <p class="tenue"><?= count($miembros) ?> de <?= MAX_MIEMBROS_HOGAR ?> personas</p>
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

            <?php if ($solicitudes): ?>
            <h3>Solicitudes para unirse (<?= count($solicitudes) ?>)</h3>
            <p class="tenue">Escanearon el código QR de uno de tus detectores. Aprueba solo a personas que conozcas.</p>
            <ul class="lista-filas">
            <?php foreach ($solicitudes as $pedido): ?>
                <li>
                    <div class="fila-principal">
                        <span class="fila-titulo"><?= e($pedido['nombre']) ?></span>
                        <span class="tenue"><?= e($pedido['email']) ?> · <?= e(date('d/m H:i', (int) $pedido['creado_ts'])) ?></span>
                    </div>
                    <form method="post" class="acciones">
                        <?= campo_csrf() ?>
                        <input type="hidden" name="solicitud_id" value="<?= (int) $pedido['id'] ?>">
                        <button type="submit" name="accion" value="aprobar" class="boton boton-principal boton-chico"<?= count($miembros) >= MAX_MIEMBROS_HOGAR ? ' disabled' : '' ?>>Aprobar</button>
                        <button type="submit" name="accion" value="rechazar" class="boton boton-peligro boton-chico" onclick="return confirm('¿Rechazar esta solicitud?');">Rechazar</button>
                    </form>
                </li>
            <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if ($es_titular && count($miembros) >= MAX_MIEMBROS_HOGAR): ?>
            <?php errores_formulario($errores_invitar); ?>
            <p class="tenue">El hogar llegó al máximo de <?= MAX_MIEMBROS_HOGAR ?> personas. Para agregar a alguien, primero quita a otra persona.</p>
            <?php elseif ($es_titular): ?>
            <h3>Agregar un familiar</h3>
            <p class="tenue">La forma más fácil: que escanee el código QR de la caja del detector y cree su cuenta; te llegará su solicitud aquí para aprobarla. También puedes agregarlo con el correo de su cuenta. Podrá ver el estado del hogar, pero no hacer cambios.</p>
            <?php errores_formulario($errores_invitar); ?>
            <form method="post" class="formulario formulario-linea" novalidate>
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="invitar">
                <label for="email">Correo de su cuenta</label>
                <input id="email" name="email" type="email" maxlength="190" required>
                <button type="submit" class="boton">Agregar</button>
            </form>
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
pie();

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
