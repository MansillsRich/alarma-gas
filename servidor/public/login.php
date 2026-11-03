<?php
// =====================================================================
//  login.php - Inicio de sesión con correo y contraseña
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

if (usuario_actual()) {
    redirigir('panel.php');
}

$errores = [];
$email = '';
$volver = destino_seguro($_GET['volver'] ?? $_POST['volver'] ?? 'panel.php');
$activando = str_starts_with($volver, '/vincular.php');      // llegó escaneando el QR de la caja
$enlace_registro = 'registro.php' . ($volver !== 'panel.php' ? '?volver=' . rawurlencode($volver) : '');

if (es_post()) {
    verificar_csrf();
    $email = mb_strtolower(texto_formulario('email', 190));
    $clave = (string) ($_POST['clave'] ?? '');

    try {
        $bd = conectar_bd();
        if (login_bloqueado($bd, $email)) {
            $errores[] = 'Demasiados intentos fallidos. Espera ' . MINUTOS_BLOQUEO . ' minutos y vuelve a intentarlo.';
        } else {
            $fila = consultar_fila($bd, 'SELECT id, email, nombre, clave_hash, es_admin FROM usuarios WHERE email = ?', 's', [$email]);
            if ($fila && password_verify($clave, $fila['clave_hash'])) {
                limpiar_intentos($bd, $email);
                if (password_needs_rehash($fila['clave_hash'], PASSWORD_DEFAULT)) {
                    consultar($bd, 'UPDATE usuarios SET clave_hash = ? WHERE id = ?', 'si', [password_hash($clave, PASSWORD_DEFAULT), $fila['id']]);
                }
                consultar($bd, 'UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', 'i', [$fila['id']]);
                abrir_sesion($fila);
                redirigir($volver);
            }
            registrar_intento_fallido($bd, $email);
            $errores[] = 'El correo o la contraseña no son correctos.';
        }
    } catch (mysqli_sql_exception $error) {
        registrar_error('login', $error);
        $errores[] = 'No se pudo iniciar sesión por un problema del servidor. Inténtalo en unos minutos.';
    }
}

encabezado('Iniciar sesión', null, '', 'pagina-acceso');
?>
<section class="acceso">
    <h1>Iniciar sesión</h1>
    <?php if ($activando): ?>
    <p class="acceso-intro">Para activar tu detector, inicia sesión con tu cuenta. Si es tu primera vez, crea una: después volverás aquí con el código listo.</p>
    <?php if (REGISTRO_ABIERTO): ?>
    <p class="acceso-registro"><a class="boton boton-ancho" href="<?= e($enlace_registro) ?>">Crear una cuenta nueva</a></p>
    <p class="acceso-separador">o inicia sesión</p>
    <?php endif; ?>
    <?php else: ?>
    <p class="acceso-intro">Revisa el estado de los detectores de gas de tu familia.</p>
    <?php endif; ?>
    <?php errores_formulario($errores); ?>
    <form method="post" class="formulario" novalidate>
        <?= campo_csrf() ?>
        <input type="hidden" name="volver" value="<?= e($volver) ?>">
        <label for="email">Correo</label>
        <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($email) ?>">
        <label for="clave">Contraseña</label>
        <input id="clave" name="clave" type="password" autocomplete="current-password" required>
        <button type="submit" class="boton boton-principal">Iniciar sesión</button>
    </form>
    <?php if (REGISTRO_ABIERTO): ?>
    <p class="acceso-pie">¿No tienes cuenta? <a href="<?= e($enlace_registro) ?>">Crea una</a></p>
    <?php endif; ?>
</section>
<?php
pie();
