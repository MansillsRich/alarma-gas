<?php
// =====================================================================
//  passkeys.php - Soporte WebAuthn / Passkeys nativo (sin librerías externas)
//
//  Permite iniciar sesión con Touch ID, Face ID, huella o PIN del equipo
//  usando claves asimétricas estándar (ES256 P-256 / RS256) y OpenSSL de PHP.
//  Este archivo está fuera de public/, así que no es accesible por web.
// =====================================================================

require_once __DIR__ . '/sesion.php';

const SEGUNDOS_DESAFIO_PASSKEY = 300;
const MAX_PASSKEYS_USUARIO = 3;

function b64url_codificar($binario)
{
    return rtrim(strtr(base64_encode((string) $binario), '+/', '-_'), '=');
}

function b64url_decodificar($texto)
{
    $limpio = trim((string) $texto);
    if ($limpio === '' || preg_match('/^[A-Za-z0-9_-]+$/', $limpio) !== 1) {
        return false;
    }
    $resto = strlen($limpio) % 4;
    if ($resto !== 0) {
        $limpio .= str_repeat('=', 4 - $resto);
    }
    return base64_decode(strtr($limpio, '-_', '+/'), true);
}

// Dominio (RP ID) sin puerto: ej. "localhost" o "alarmagas-uct.duckdns.org"
function passkey_rp_id()
{
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (str_starts_with($host, '[')) {
        return preg_replace('/^\[([^\]]+)\](:\d+)?$/', '$1', $host);
    }
    return preg_replace('/:\d+$/', '', $host);
}

function passkey_origen_actual()
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    return ($host === '') ? '' : ((hay_https() ? 'https://' : 'http://') . $host);
}

// El estándar WebAuthn exige HTTPS en un dominio real, o bien "localhost" en desarrollo
function passkeys_disponibles_en_host()
{
    $rp_id = passkey_rp_id();
    if ($rp_id === '') {
        return false;
    }
    if ($rp_id === 'localhost') {
        return true;
    }
    return hay_https() && filter_var($rp_id, FILTER_VALIDATE_IP) === false;
}

function crear_desafio_passkey($tipo)
{
    iniciar_sesion();
    $desafio = b64url_codificar(random_bytes(32));
    $_SESSION['passkey_desafio'] = [
        'valor'  => $desafio,
        'tipo'   => $tipo,
        'expira' => time() + SEGUNDOS_DESAFIO_PASSKEY,
    ];
    return $desafio;
}

function consumir_desafio_passkey($tipo_esperado)
{
    iniciar_sesion();
    $guardado = $_SESSION['passkey_desafio'] ?? null;
    unset($_SESSION['passkey_desafio']);
    if (!is_array($guardado)
        || ($guardado['tipo'] ?? '') !== $tipo_esperado
        || (int) ($guardado['expira'] ?? 0) < time()
        || empty($guardado['valor'])
    ) {
        return null;
    }
    return (string) $guardado['valor'];
}

// Convierte una clave pública SubjectPublicKeyInfo (DER) entregada por el navegador a PEM
function spki_der_a_pem($spki_der)
{
    if (!is_string($spki_der) || strlen($spki_der) < 32 || strlen($spki_der) > 2048) {
        return null;
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki_der), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
    return openssl_pkey_get_public($pem) !== false ? $pem : null;
}

// Verifica clientDataJSON (tipo de ceremonia, challenge de un solo uso y origen exacto)
function verificar_client_data_webauthn($client_data_bin, $tipo_esperado, $desafio_esperado)
{
    if (!is_string($client_data_bin) || $desafio_esperado === null) {
        return false;
    }
    $datos = json_decode($client_data_bin, true);
    if (!is_array($datos)) {
        return false;
    }
    if (($datos['type'] ?? '') !== $tipo_esperado) {
        return false;
    }
    if (!hash_equals($desafio_esperado, (string) ($datos['challenge'] ?? ''))) {
        return false;
    }
    return hash_equals(passkey_origen_actual(), (string) ($datos['origin'] ?? ''));
}

// Verifica authenticatorData (hash SHA-256 del dominio RP ID y bit de presencia de usuario)
// Devuelve el contador de firmas (int) o null si no es válido.
function verificar_auth_data_webauthn($auth_data_bin)
{
    if (!is_string($auth_data_bin) || strlen($auth_data_bin) < 37) {
        return null;
    }
    $rp_hash_esperado = hash('sha256', passkey_rp_id(), true);
    $rp_hash_recibido = substr($auth_data_bin, 0, 32);
    if (!hash_equals($rp_hash_esperado, $rp_hash_recibido)) {
        return null;
    }
    $flags = ord($auth_data_bin[32]);
    if (($flags & 0x01) === 0) {       // bit UP (User Present) obligatorio
        return null;
    }
    $desempacado = unpack('Ncontador', substr($auth_data_bin, 33, 4));
    return (int) $desempacado['contador'];
}
