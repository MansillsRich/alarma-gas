<?php
// =====================================================================
//  login.php - Inicio de sesión multi-método (Acceso rápido, Google,
//  Correo electrónico y Código QR de activación)
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

if (usuario_actual()) {
    redirigir('panel.php');
}

$errores = [];
$email = '';
$recordar = !es_post() || isset($_POST['recordar']);
$volver = destino_seguro($_GET['volver'] ?? $_POST['volver'] ?? 'panel.php');

// Si escribió un código de caja desde la pestaña QR de login, prepara el destino a vincular.php
if (!es_post() && !empty($_GET['codigo_caja'])) {
    $limpio_caja = normalizar_codigo($_GET['codigo_caja']);
    if (strlen($limpio_caja) === 8) {
        $volver = '/vincular.php?codigo=' . rawurlencode(formato_codigo($limpio_caja));
    }
}

$activando = str_starts_with($volver, '/vincular.php');
$modo_inicial = (!empty($errores) || es_post() || ($_GET['modo'] ?? '') === 'correo') ? 'correo' : 'metodos';
$enlace_registro = 'registro.php' . ($volver !== 'panel.php' ? '?volver=' . rawurlencode($volver) : '');
$enlace_google = 'google_auth.php' . ($volver !== 'panel.php' ? '?volver=' . rawurlencode($volver) : '');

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
                if ($recordar) {
                    recordar_sesion($bd, (int) $fila['id']);
                }
                redirigir($volver);
            }
            registrar_intento_fallido($bd, $email);
            $errores[] = 'El correo o la contraseña no coinciden.';
        }
    } catch (mysqli_sql_exception $error) {
        registrar_error('login', $error);
        $errores[] = 'No se pudo iniciar sesión por un problema temporal del servidor.';
    }
    $modo_inicial = 'correo';
}

encabezado('Iniciar sesión', null, '', 'pagina-acceso');
?>
<section class="auth-contenedor" aria-labelledby="auth-titulo">
    <div class="auth-caja">
        <div class="auth-marca">
            <?= logo_gassafe('completo', 'auth-logo', NOMBRE_SITIO) ?>
        </div>

        <header class="auth-cabecera">
            <h1 id="auth-titulo">Iniciar sesión en GasSafe</h1>
            <?php if ($activando): ?>
            <p class="auth-subtitulo auth-subtitulo-activo">Ingresa a tu cuenta para terminar de activar tu detector.</p>
            <?php elseif (str_starts_with($volver, '/invitacion.php')): ?>
            <p class="auth-subtitulo auth-subtitulo-activo">Ingresa a tu cuenta para aceptar la invitación familiar.</p>
            <?php else: ?>
            <p class="auth-subtitulo" id="auth-subtitulo">Elige un método seguro para continuar</p>
            <?php endif; ?>
        </header>

        <?php errores_formulario($errores); ?>
        <p class="aviso aviso-error passkey-error" id="passkey-login-error" role="alert" hidden></p>

        <!-- Vista 1: Selector principal de métodos de acceso -->
        <div class="auth-vista" id="vista-metodos"<?= $modo_inicial !== 'metodos' ? ' hidden' : '' ?>>
            <div class="auth-metodos" id="bloque-passkey-login">
                <button type="button" class="boton-metodo boton-metodo-destacado" id="boton-passkey-login" data-csrf="<?= e(token_csrf()) ?>" data-volver="<?= e($volver) ?>">
                    <span class="metodo-icono" aria-hidden="true">
                        <svg class="icono"><use href="#i-huella"/></svg>
                    </span>
                    <span class="metodo-texto">Acceso rápido</span>
                </button>

                <a class="boton-metodo" href="<?= e($enlace_google) ?>">
                    <span class="metodo-icono" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20">
                            <path fill="#EA4335" d="M12 10.2v3.9h5.4c-.2 1.3-1.6 3.8-5.4 3.8-3.3 0-6-2.7-6-6s2.7-6 6-6c1.9 0 3.1.8 3.8 1.5l2.6-2.5C16.8 3.4 14.6 2.5 12 2.5A9.5 9.5 0 0 0 2.5 12 9.5 9.5 0 0 0 12 21.5c5.5 0 9.1-3.8 9.1-9.2 0-.6-.1-1.1-.2-1.6H12z"/>
                            <path fill="#34A853" d="M3.6 7.4l3.2 2.4C7.7 7.6 9.7 6 12 6c1.9 0 3.1.8 3.8 1.5l2.6-2.5C16.8 3.4 14.6 2.5 12 2.5 8.3 2.5 5.1 4.6 3.6 7.4z" opacity=".01"/>
                            <path fill="#FBBC05" d="M2.5 12c0 1.6.4 3.1 1.1 4.4l3.3-2.6c-.2-.6-.4-1.2-.4-1.8s.2-1.2.4-1.8L3.6 7.6A9.4 9.4 0 0 0 2.5 12z"/>
                            <path fill="#34A853" d="M12 21.5c2.6 0 4.8-.9 6.4-2.4l-3.1-2.4c-.8.6-1.9 1-3.3 1-2.5 0-4.7-1.7-5.5-4l-3.3 2.5c1.6 3.1 4.8 5.3 8.8 5.3z"/>
                            <path fill="#4285F4" d="M21.1 12.3c0-.7-.1-1.3-.2-2H12v3.9h5.2c-.3 1.3-1 2.3-2.1 3l3.1 2.4c1.8-1.7 2.9-4.2 2.9-7.3z"/>
                        </svg>
                    </span>
                    <span class="metodo-texto">Continuar con Google</span>
                </a>

                <a class="boton-metodo" href="login.php?modo=correo<?= $volver !== 'panel.php' ? '&volver=' . rawurlencode($volver) : '' ?>" id="abrir-vista-correo">
                    <span class="metodo-icono" aria-hidden="true">
                        <svg class="icono"><use href="#i-usuario"/></svg>
                    </span>
                    <span class="metodo-texto">Usar correo electrónico</span>
                </a>

                <?php if (!$activando): ?>
                <button type="button" class="boton-metodo" id="abrir-vista-qr">
                    <span class="metodo-icono" aria-hidden="true">
                        <svg class="icono"><use href="#i-qr"/></svg>
                    </span>
                    <span class="metodo-texto">Activar detector con código</span>
                </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Vista 2: Pestaña de Correo electrónico y contraseña -->
        <div class="auth-vista" id="vista-correo"<?= $modo_inicial !== 'correo' ? ' hidden' : '' ?>>
            <button type="button" class="auth-volver" id="volver-a-metodos">
                <svg class="icono" aria-hidden="true"><use href="#i-flecha-izq"/></svg>
                <span>Todas las opciones de ingreso</span>
            </button>

            <form method="post" class="auth-formulario" novalidate>
                <?= campo_csrf() ?>
                <input type="hidden" name="volver" value="<?= e($volver) ?>">

                <div class="auth-campo">
                    <label for="email">Correo electrónico</label>
                    <input id="email" name="email" type="email" autocomplete="email webauthn" placeholder="nombre@correo.com" required value="<?= e($email) ?>">
                </div>

                <div class="auth-campo">
                    <label for="clave">Contraseña</label>
                    <div class="campo-clave-wrap">
                        <input id="clave" name="clave" type="password" autocomplete="current-password" placeholder="Ingresa tu contraseña" required>
                        <button type="button" class="boton-ojo" id="toggle-clave" aria-label="Mostrar u ocultar contraseña">
                            <svg class="icono" aria-hidden="true"><use id="icono-ojo-uso" href="#i-ojo"/></svg>
                        </button>
                    </div>
                </div>

                <label class="casilla auth-recordar">
                    <input type="checkbox" id="recordar" name="recordar" value="1"<?= $recordar ? ' checked' : '' ?>>
                    <span>Mantener mi sesión activa por <?= (int) DIAS_RECORDAR ?> días</span>
                </label>

                <button type="submit" class="boton-auth-submit">Iniciar sesión</button>
            </form>
        </div>

        <!-- Vista 3: Ingresar con el código de una caja nueva -->
        <div class="auth-vista" id="vista-qr" hidden>
            <button type="button" class="auth-volver" id="volver-desde-qr">
                <svg class="icono" aria-hidden="true"><use href="#i-flecha-izq"/></svg>
                <span>Volver</span>
            </button>
            <p class="auth-ayuda-qr">Apunta la cámara de tu teléfono al código QR de la etiqueta del detector, o escribe aquí el código de 8 caracteres para dejarlo listo antes de entrar:</p>
            <form method="get" action="login.php" class="auth-formulario">
                <div class="auth-campo">
                    <label for="codigo_caja">Código de la caja</label>
                    <input id="codigo_caja" name="codigo_caja" class="entrada-codigo" maxlength="12" placeholder="AB12-CD34" required autocomplete="off" autocapitalize="characters">
                </div>
                <button type="submit" class="boton-auth-submit">Continuar con este código</button>
            </form>
        </div>

        <?php if (REGISTRO_ABIERTO): ?>
        <footer class="auth-pie">
            <span>¿No tienes una cuenta?</span>
            <a href="<?= e($enlace_registro) ?>">Regístrate</a>
        </footer>
        <?php endif; ?>
    </div>
</section>
<?php
pie(['js/passkey.js']);
