<?php
// =====================================================================
//  perfil.php - Datos personales y cambio de contraseña
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_sesion();
$errores_datos = [];
$errores_clave = [];

try {
    $bd = conectar_bd();

    if (es_post()) {
        verificar_csrf();
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'datos') {
            $nombre = texto_formulario('nombre', 80);
            $telefono = texto_formulario('telefono', 30);
            if (mb_strlen($nombre) < 2) {
                $errores_datos[] = 'Escribe tu nombre.';
            }
            if (!telefono_valido($telefono)) {
                $errores_datos[] = 'El teléfono solo puede tener números, espacios y el signo +.';
            }
            if (!$errores_datos) {
                consultar($bd, 'UPDATE usuarios SET nombre = ?, telefono = NULLIF(?, \'\') WHERE id = ?', 'ssi', [$nombre, $telefono, $usuario['id']]);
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
                session_regenerate_id(true);
                avisar('exito', 'Cambiaste tu contraseña.');
                redirigir('perfil.php');
            }
        }
    }

    $perfil = consultar_fila($bd, 'SELECT email, nombre, telefono, creado_en FROM usuarios WHERE id = ?', 'i', [$usuario['id']]);
} catch (mysqli_sql_exception $error) {
    registrar_error('perfil', $error);
    http_response_code(500);
    exit('No se pudo cargar tu perfil. Inténtalo en unos minutos.');
}

// Si el formulario de datos tuvo errores, se muestra lo que escribió la persona
$reenvio = ($_POST['accion'] ?? '') === 'datos';
$nombre = $reenvio ? texto_formulario('nombre', 80) : $perfil['nombre'];
$telefono = $reenvio ? texto_formulario('telefono', 30) : (string) $perfil['telefono'];

encabezado('Perfil', $usuario, 'perfil');
?>
<header class="pagina-cabecera">
    <h1>Perfil</h1>
    <p class="subtitulo"><?= e($perfil['email']) ?></p>
</header>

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
<?php
pie();
