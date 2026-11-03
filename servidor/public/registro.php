<?php
// =====================================================================
//  registro.php - Crear una cuenta nueva
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

if (usuario_actual()) {
    redirigir('panel.php');
}

$errores = [];
$nombre = '';
$email = '';
// Si llegó desde el QR de la caja, después de registrarse vuelve a vincular.php con el código
$volver = destino_seguro($_GET['volver'] ?? $_POST['volver'] ?? '');
$activando = str_starts_with($volver, '/vincular.php');

if (REGISTRO_ABIERTO && es_post()) {
    verificar_csrf();
    $nombre = texto_formulario('nombre', 80);
    $email = mb_strtolower(texto_formulario('email', 190));
    $clave = (string) ($_POST['clave'] ?? '');
    $clave2 = (string) ($_POST['clave2'] ?? '');

    if (mb_strlen($nombre) < 2) {
        $errores[] = 'Escribe tu nombre.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errores[] = 'Escribe un correo válido, por ejemplo nombre@gmail.com.';
    }
    if (strlen($clave) < 8) {
        $errores[] = 'La contraseña debe tener al menos 8 caracteres.';
    } elseif ($clave !== $clave2) {
        $errores[] = 'Las dos contraseñas no coinciden.';
    }

    if (!$errores) {
        try {
            $bd = conectar_bd();
            $existe = consultar_fila($bd, 'SELECT id FROM usuarios WHERE email = ?', 's', [$email]);
            if ($existe) {
                $errores[] = 'Ya existe una cuenta con ese correo. Inicia sesión.';
            } else {
                consultar(
                    $bd,
                    'INSERT INTO usuarios (email, clave_hash, nombre, ultimo_acceso) VALUES (?, ?, ?, NOW())',
                    'sss',
                    [$email, password_hash($clave, PASSWORD_DEFAULT), $nombre]
                );
                $id = (int) mysqli_insert_id($bd);
                abrir_sesion(['id' => $id, 'email' => $email, 'nombre' => $nombre, 'es_admin' => 0]);
                if ($activando) {
                    avisar('exito', 'Cuenta creada. Ahora agrega tu detector.');
                    redirigir($volver);
                }
                avisar('exito', 'Cuenta creada. Ahora crea tu primer hogar.');
                redirigir('hogar.php');
            }
        } catch (mysqli_sql_exception $error) {
            registrar_error('registro', $error);
            $errores[] = 'No se pudo crear la cuenta por un problema del servidor. Inténtalo en unos minutos.';
        }
    }
}

encabezado('Crear cuenta', null, '', 'pagina-acceso');
?>
<section class="acceso">
    <h1>Crear cuenta</h1>
    <?php if (!REGISTRO_ABIERTO): ?>
    <p class="acceso-intro">El registro está cerrado por ahora. Pide una cuenta al administrador.</p>
    <?php else: ?>
    <p class="acceso-intro"><?= $activando ? 'Crea tu cuenta y enseguida agregamos tu detector con el código de la caja.' : 'Con tu cuenta podrás vincular tu detector y ver su estado desde cualquier lugar.' ?></p>
    <?php errores_formulario($errores); ?>
    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <?php if ($activando): ?><input type="hidden" name="volver" value="<?= e($volver) ?>"><?php endif; ?>
        <label for="nombre">Nombre</label>
        <input id="nombre" name="nombre" autocomplete="name" required maxlength="80" value="<?= e($nombre) ?>">
        <label for="email">Correo</label>
        <input id="email" name="email" type="email" autocomplete="email" required maxlength="190" value="<?= e($email) ?>">
        <label for="clave">Contraseña</label>
        <input id="clave" name="clave" type="password" autocomplete="new-password" required minlength="8">
        <p class="ayuda">Al menos 8 caracteres.</p>
        <label for="clave2">Repite la contraseña</label>
        <input id="clave2" name="clave2" type="password" autocomplete="new-password" required minlength="8">
        <button type="submit" class="boton boton-principal">Crear cuenta</button>
    </form>
    <?php endif; ?>
    <p class="acceso-pie">¿Ya tienes cuenta? <a href="<?= e('login.php' . ($activando ? '?volver=' . rawurlencode($volver) : '')) ?>">Inicia sesión</a></p>
</section>
<?php
pie();
