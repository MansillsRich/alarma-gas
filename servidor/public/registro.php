<?php
// =====================================================================
//  registro.php - Crear una cuenta nueva en GasSafe
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

if (usuario_actual()) {
    redirigir('panel.php');
}

$errores = [];
$nombre = '';
$email = '';
$volver = destino_seguro($_GET['volver'] ?? $_POST['volver'] ?? '');
$activando = str_starts_with($volver, '/vincular.php');
$invitado = str_starts_with($volver, '/invitacion.php');
$con_destino = $activando || $invitado;
$enlace_google = 'google_auth.php' . ($con_destino ? '?volver=' . rawurlencode($volver) : '');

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
                recordar_sesion($bd, $id);
                if ($con_destino) {
                    avisar('exito', $activando ? 'Cuenta creada. Ahora agrega tu detector.' : 'Cuenta creada. Ahora acepta la invitación.');
                    redirigir($volver);
                }
                avisar('exito', 'Cuenta creada. Ahora registra tu primer hogar.');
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
<section class="auth-contenedor" aria-labelledby="registro-titulo">
    <div class="auth-caja">
        <div class="auth-marca">
            <?= logo_gassafe('completo', 'auth-logo', NOMBRE_SITIO) ?>
        </div>

        <header class="auth-cabecera">
            <h1 id="registro-titulo">Crear cuenta en GasSafe</h1>
            <?php if (!REGISTRO_ABIERTO): ?>
            <p class="auth-subtitulo">El registro público está cerrado por ahora. Solicita acceso al administrador.</p>
            <?php else: ?>
            <p class="auth-subtitulo"><?= $activando ? 'Crea tu cuenta para terminar de activar el detector de tu caja.' : ($invitado ? 'Crea tu cuenta para sumarte al hogar que te invitó.' : 'Protege y monitorea tu hogar desde cualquier dispositivo.') ?></p>
            <?php endif; ?>
        </header>

        <?php if (REGISTRO_ABIERTO): ?>
        <?php errores_formulario($errores); ?>

        <div class="auth-metodos">
            <a class="boton-metodo" href="<?= e($enlace_google) ?>">
                <span class="metodo-icono" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="20" height="20">
                        <path fill="#EA4335" d="M12 10.2v3.9h5.4c-.2 1.3-1.6 3.8-5.4 3.8-3.3 0-6-2.7-6-6s2.7-6 6-6c1.9 0 3.1.8 3.8 1.5l2.6-2.5C16.8 3.4 14.6 2.5 12 2.5A9.5 9.5 0 0 0 2.5 12 9.5 9.5 0 0 0 12 21.5c5.5 0 9.1-3.8 9.1-9.2 0-.6-.1-1.1-.2-1.6H12z"/>
                        <path fill="#FBBC05" d="M2.5 12c0 1.6.4 3.1 1.1 4.4l3.3-2.6c-.2-.6-.4-1.2-.4-1.8s.2-1.2.4-1.8L3.6 7.6A9.4 9.4 0 0 0 2.5 12z"/>
                        <path fill="#34A853" d="M12 21.5c2.6 0 4.8-.9 6.4-2.4l-3.1-2.4c-.8.6-1.9 1-3.3 1-2.5 0-4.7-1.7-5.5-4l-3.3 2.5c1.6 3.1 4.8 5.3 8.8 5.3z"/>
                        <path fill="#4285F4" d="M21.1 12.3c0-.7-.1-1.3-.2-2H12v3.9h5.2c-.3 1.3-1 2.3-2.1 3l3.1 2.4c1.8-1.7 2.9-4.2 2.9-7.3z"/>
                    </svg>
                </span>
                <span class="metodo-texto">Registrarse con Google</span>
            </a>
        </div>

        <div class="auth-divisor"><span>o con tu correo electrónico</span></div>

        <form method="post" class="auth-formulario" novalidate>
            <?= campo_csrf() ?>
            <?php if ($con_destino): ?><input type="hidden" name="volver" value="<?= e($volver) ?>"><?php endif; ?>

            <div class="auth-campo">
                <label for="nombre">Nombre completo</label>
                <input id="nombre" name="nombre" autocomplete="name" required maxlength="80" placeholder="Ej. Rosa Muñoz" value="<?= e($nombre) ?>">
            </div>

            <div class="auth-campo">
                <label for="email">Correo electrónico</label>
                <input id="email" name="email" type="email" autocomplete="email" required maxlength="190" placeholder="nombre@correo.com" value="<?= e($email) ?>">
            </div>

            <div class="auth-campo">
                <label for="clave">Contraseña <span class="opcional">(mínimo 8 caracteres)</span></label>
                <input id="clave" name="clave" type="password" autocomplete="new-password" required minlength="8" placeholder="Crea una contraseña segura">
            </div>

            <div class="auth-campo">
                <label for="clave2">Confirmar contraseña</label>
                <input id="clave2" name="clave2" type="password" autocomplete="new-password" required minlength="8" placeholder="Repite la contraseña">
            </div>

            <button type="submit" class="boton-auth-submit">Crear cuenta</button>
        </form>
        <?php endif; ?>

        <footer class="auth-pie">
            <span>¿Ya tienes una cuenta?</span>
            <a href="<?= e('login.php' . ($con_destino ? '?volver=' . rawurlencode($volver) : '')) ?>">Inicia sesión</a>
        </footer>
    </div>
</section>
<?php
pie();
