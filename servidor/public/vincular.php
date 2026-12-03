<?php
// =====================================================================
//  vincular.php - Agregar un equipo a un hogar con el código de su caja
//
//  Dos formas de llegar:
//   - Escaneando el QR de la etiqueta: abre vincular.php?codigo=AB12-CD34
//     (si no hay sesión, pasa por login o registro y vuelve aquí).
//   - Escribiendo el código a mano.
//  Si la cuenta todavía no tiene hogares, se crea uno en el mismo paso.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_sesion();
$errores = [];
$aviso_codigo = null;       // estado del código leído del QR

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
            $errores[] = 'Este equipo ya está vinculado a otra cuenta. Pídele a esa persona que lo desvincule desde su hogar y vuelve a escanear el código.';
        } else {
            $aviso_codigo = formato_codigo($codigo);
        }
    }

    if (es_post()) {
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
            } elseif ($equipo['hogar_id'] !== null) {
                $errores[] = 'Ese equipo ya está vinculado a un hogar. Si es tuyo, desvincúlalo primero desde ese hogar.';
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

encabezado('Agregar equipo', $usuario, 'panel');
?>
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
