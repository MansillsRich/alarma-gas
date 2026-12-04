<?php
// =====================================================================
//  google_auth.php - Inicio de sesión con Google (OAuth 2.0 / OpenID Connect)
//  Sin librerías externas: usa flujos nativos de PHP + OpenSSL.
// =====================================================================

require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../avisos.php';

if (usuario_actual()) {
    redirigir('panel.php');
}

function url_callback_google()
{
    $base = url_base(true);
    if ($base !== '') {
        return $base . '/google_auth.php';
    }
    $esquema = hay_https() ? 'https://' : 'http://';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080'));
    return $esquema . $host . '/google_auth.php';
}

function google_oauth_configurado()
{
    return GOOGLE_CLIENT_ID !== '' && GOOGLE_CLIENT_SECRET !== '';
}

iniciar_sesion();

// Si aún no se cargaron las credenciales en servidor/config.php, informa con claridad
if (!google_oauth_configurado()) {
    $uri = url_callback_google();
    avisar(
        'info',
        'Para activar el ingreso con Google, agrega GOOGLE_CLIENT_ID y GOOGLE_CLIENT_SECRET en servidor/config.php (URI de redirección: ' . $uri . '). Mientras tanto usa Acceso rápido o tu correo.'
    );
    redirigir('login.php');
}

// ------------------------------------------------------------------
//  1. Inicio del flujo: redirigir al selector de cuentas de Google
// ------------------------------------------------------------------
if (!isset($_GET['code']) && !isset($_GET['error'])) {
    $volver = destino_seguro($_GET['volver'] ?? 'panel.php');
    $estado = bin2hex(random_bytes(24));
    $_SESSION['google_oauth'] = [
        'estado' => $estado,
        'volver' => $volver,
        'expira' => time() + 600,
    ];

    $parametros = http_build_query([
        'client_id'     => GOOGLE_CLIENT_ID,
        'redirect_uri'  => url_callback_google(),
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $estado,
        'prompt'        => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);

    redirigir('https://accounts.google.com/o/oauth2/v2/auth?' . $parametros);
}

// ------------------------------------------------------------------
//  2. Retorno desde Google (validación de estado, token y perfil)
// ------------------------------------------------------------------
$guardado = $_SESSION['google_oauth'] ?? null;
unset($_SESSION['google_oauth']);
$volver = destino_seguro($guardado['volver'] ?? 'panel.php');

if (!empty($_GET['error'])) {
    if ($_GET['error'] !== 'access_denied') {
        avisar('error', 'Google no pudo completar el inicio de sesión (' . (string) $_GET['error'] . ').');
    }
    redirigir('login.php' . ($volver !== 'panel.php' ? '?volver=' . rawurlencode($volver) : ''));
}

$estado_recibido = (string) ($_GET['state'] ?? '');
if (!is_array($guardado)
    || (int) ($guardado['expira'] ?? 0) < time()
    || empty($guardado['estado'])
    || !hash_equals((string) $guardado['estado'], $estado_recibido)
) {
    avisar('error', 'La solicitud de inicio de sesión con Google expiró. Inténtalo de nuevo.');
    redirigir('login.php');
}

// Intercambiar el código de autorización por el access_token
$cuerpo_token = http_build_query([
    'code'          => (string) $_GET['code'],
    'client_id'     => GOOGLE_CLIENT_ID,
    'client_secret' => GOOGLE_CLIENT_SECRET,
    'redirect_uri'  => url_callback_google(),
    'grant_type'    => 'authorization_code',
], '', '&', PHP_QUERY_RFC3986);

[$http_tok, $json_tok] = peticion_http(
    'https://oauth2.googleapis.com/token',
    'POST',
    $cuerpo_token,
    12,
    ['Content-Type: application/x-www-form-urlencoded']
);
$datos_tok = json_decode($json_tok, true);
$access_token = (string) ($datos_tok['access_token'] ?? '');

if ($http_tok !== 200 || $access_token === '') {
    avisar('error', 'No se pudo validar tu cuenta con Google. Inténtalo nuevamente.');
    redirigir('login.php');
}

// Consultar los datos verificados de la cuenta de Google
[$http_usr, $json_usr] = peticion_http(
    'https://openidconnect.googleapis.com/v1/userinfo',
    'GET',
    null,
    10,
    ['Authorization: Bearer ' . $access_token]
);
$perfil_google = json_decode($json_usr, true);

$google_id = trim((string) ($perfil_google['sub'] ?? ''));
$email = mb_strtolower(trim((string) ($perfil_google['email'] ?? '')));
$verificado = !empty($perfil_google['email_verified']);
$nombre = mb_substr(trim((string) ($perfil_google['name'] ?? '')), 0, 80);
if ($nombre === '' && $email !== '') {
    $nombre = mb_substr(strstr($email, '@', true) ?: 'Usuario', 0, 80);
}

if ($http_usr !== 200 || $google_id === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$verificado) {
    avisar('error', 'Tu cuenta de Google debe tener una dirección de correo verificada.');
    redirigir('login.php');
}

try {
    $bd = conectar_bd();
    $fila = consultar_fila(
        $bd,
        'SELECT id, email, nombre, es_admin, google_id, correo_verificado FROM usuarios WHERE google_id = ? OR email = ? ORDER BY (google_id = ?) DESC LIMIT 1',
        'sss',
        [$google_id, $email, $google_id]
    );

    if ($fila) {
        if (empty($fila['google_id']) && (int) $fila['correo_verificado'] !== 1) {
            // La cuenta se creó con contraseña y nadie comprobó que el correo fuera de quien la creó.
            // Unirla a Google dejaría entrar a esa persona a una cuenta que otro puede controlar
            // (o al revés), así que se pide entrar con la contraseña.
            registrar_error('google_auth', new RuntimeException('Google no se unió a la cuenta ' . $fila['id'] . ' (correo sin verificar)'));
            avisar('error', 'Ya existe una cuenta con ' . $email . ' creada con contraseña. Por seguridad no la unimos a Google automáticamente: inicia sesión con tu contraseña.');
            redirigir('login.php' . ($volver !== 'panel.php' ? '?volver=' . rawurlencode($volver) : ''));
        }
        if (empty($fila['google_id'])) {
            consultar($bd, 'UPDATE usuarios SET google_id = ?, correo_verificado = 1, ultimo_acceso = NOW() WHERE id = ?', 'si', [$google_id, $fila['id']]);
        } else {
            consultar($bd, 'UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', 'i', [$fila['id']]);
        }
        abrir_sesion($fila);
        recordar_sesion($bd, (int) $fila['id']);
        redirigir($volver);
    }

    if (!REGISTRO_ABIERTO) {
        avisar('error', 'No existe una cuenta registrada con ' . $email . ' y el registro está cerrado.');
        redirigir('login.php');
    }

    // Crear cuenta nueva vinculada a Google
    $clave_azar = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    consultar(
        $bd,
        'INSERT INTO usuarios (email, clave_hash, nombre, google_id, correo_verificado, ultimo_acceso) VALUES (?, ?, ?, ?, 1, NOW())',
        'ssss',
        [$email, $clave_azar, $nombre, $google_id]
    );
    $nuevo_id = (int) mysqli_insert_id($bd);
    abrir_sesion(['id' => $nuevo_id, 'email' => $email, 'nombre' => $nombre, 'es_admin' => 0]);
    recordar_sesion($bd, $nuevo_id);

    if (str_starts_with($volver, '/vincular.php') || str_starts_with($volver, '/invitacion.php')) {
        avisar('exito', str_starts_with($volver, '/vincular.php') ? 'Cuenta vinculada con Google. Ahora agrega tu detector.' : 'Cuenta creada con Google. Ahora acepta la invitación.');
        redirigir($volver);
    }
    avisar('exito', '¡Bienvenido, ' . $nombre . '! Tu cuenta con Google ya está lista.');
    redirigir('panel.php');
} catch (mysqli_sql_exception $error) {
    registrar_error('google_auth', $error);
    avisar('error', 'Error del servidor al iniciar sesión con Google.');
    redirigir('login.php');
}
