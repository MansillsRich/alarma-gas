<?php
// =====================================================================
//  Sesiones, protección CSRF, mensajes y permisos.
//  Lo incluyen todas las páginas que necesitan saber quién está conectado.
// =====================================================================

require_once __DIR__ . '/funciones.php';

function hay_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function iniciar_sesion()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('alarma_sesion');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => hay_https(),     // con HTTPS la cookie nunca viaja sin cifrar
        'httponly' => true,            // JavaScript no puede leerla
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Cabeceras de seguridad para todas las páginas HTML
function cabeceras_seguridad()
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    if (hay_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
}

// ---------- Usuario conectado y cookie persistente ("Recordarme") ----------

const COOKIE_RECORDAR = 'alarma_recordar';
const DIAS_RECORDAR = 30;

function fijar_cookie_recordar($valor, $expira)
{
    setcookie(COOKIE_RECORDAR, $valor, [
        'expires'  => $expira,
        'path'     => '/',
        'secure'   => hay_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function borrar_cookie_recordar()
{
    fijar_cookie_recordar('', time() - 3600);
    unset($_COOKIE[COOKIE_RECORDAR]);
}

// Guarda un token dividido (selector:validador) por 30 días. En la base de datos
// solo se almacena el SHA-256 del validador, nunca el valor en claro.
function recordar_sesion($bd, $usuario_id)
{
    $selector = bin2hex(random_bytes(12));
    $validador = bin2hex(random_bytes(32));
    $expira = time() + (DIAS_RECORDAR * 86400);

    consultar($bd, 'DELETE FROM sesiones_recordadas WHERE expira_en <= NOW()');
    consultar(
        $bd,
        'INSERT INTO sesiones_recordadas (usuario_id, selector, validador_hash, expira_en)
         VALUES (?, ?, ?, FROM_UNIXTIME(?))',
        'issi',
        [(int) $usuario_id, $selector, hash('sha256', $validador), $expira]
    );
    fijar_cookie_recordar($selector . ':' . $validador, $expira);
}

function restaurar_sesion_recordada()
{
    $cookie = (string) ($_COOKIE[COOKIE_RECORDAR] ?? '');
    if ($cookie === '' || !str_contains($cookie, ':')) {
        return null;
    }
    [$selector, $validador] = explode(':', $cookie, 2);
    if (preg_match('/^[0-9a-f]{24}$/', $selector) !== 1 || preg_match('/^[0-9a-f]{64}$/', $validador) !== 1) {
        borrar_cookie_recordar();
        return null;
    }

    try {
        $bd = conectar_bd();
        $fila = consultar_fila(
            $bd,
            'SELECT s.id AS sesion_id, s.validador_hash, u.id, u.email, u.nombre, u.es_admin
             FROM sesiones_recordadas s JOIN usuarios u ON u.id = s.usuario_id
             WHERE s.selector = ? AND s.expira_en > NOW()',
            's',
            [$selector]
        );
        if (!$fila || !hash_equals($fila['validador_hash'], hash('sha256', $validador))) {
            if ($fila) {
                consultar($bd, 'DELETE FROM sesiones_recordadas WHERE id = ?', 'i', [$fila['sesion_id']]);
            }
            borrar_cookie_recordar();
            return null;
        }

        // Rota el validador en cada restauración para evitar reutilización de cookies robadas
        $nuevo_validador = bin2hex(random_bytes(32));
        $expira = time() + (DIAS_RECORDAR * 86400);
        consultar(
            $bd,
            'UPDATE sesiones_recordadas SET validador_hash = ?, expira_en = FROM_UNIXTIME(?) WHERE id = ?',
            'sii',
            [hash('sha256', $nuevo_validador), $expira, $fila['sesion_id']]
        );
        consultar($bd, 'UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', 'i', [$fila['id']]);
        fijar_cookie_recordar($selector . ':' . $nuevo_validador, $expira);

        abrir_sesion($fila);
        return $_SESSION['usuario'];
    } catch (Throwable $error) {
        return null;
    }
}

function usuario_actual()
{
    iniciar_sesion();
    if (isset($_SESSION['usuario'])) {
        return $_SESSION['usuario'];
    }
    return restaurar_sesion_recordada();
}

function exigir_sesion()
{
    $usuario = usuario_actual();
    if ($usuario === null) {
        $destino = $_SERVER['REQUEST_URI'] ?? '/panel.php';
        redirigir('login.php?volver=' . urlencode($destino));
    }
    return $usuario;
}

function exigir_admin()
{
    $usuario = exigir_sesion();
    if (empty($usuario['es_admin'])) {
        http_response_code(403);
        exit('Esta página es solo para administradores.');
    }
    return $usuario;
}

function abrir_sesion($fila)
{
    iniciar_sesion();
    session_regenerate_id(true);       // evita la fijación de sesión
    $_SESSION['usuario'] = [
        'id'       => (int) $fila['id'],
        'email'    => $fila['email'],
        'nombre'   => $fila['nombre'],
        'es_admin' => (int) $fila['es_admin'] === 1,
    ];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function cerrar_sesion()
{
    iniciar_sesion();
    $cookie = (string) ($_COOKIE[COOKIE_RECORDAR] ?? '');
    if ($cookie !== '' && str_contains($cookie, ':')) {
        [$selector] = explode(':', $cookie, 2);
        if (preg_match('/^[0-9a-f]{24}$/', $selector) === 1) {
            try {
                $bd = conectar_bd();
                consultar($bd, 'DELETE FROM sesiones_recordadas WHERE selector = ?', 's', [$selector]);
            } catch (Throwable $error) {
            }
        }
    }
    borrar_cookie_recordar();
    $_SESSION = [];
    $parametros = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $parametros['path'],
        'secure'   => $parametros['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_destroy();
}

// Destino seguro después de iniciar sesión: solo rutas de este mismo sitio
function destino_seguro($ruta)
{
    if (is_string($ruta) && preg_match('#^/[A-Za-z0-9_./?=&%-]*$#', $ruta) === 1 && strpos($ruta, '//') === false) {
        return $ruta;
    }
    return 'panel.php';
}

// ---------- CSRF: cada formulario lleva un token secreto de la sesión ----------

function token_csrf()
{
    iniciar_sesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function campo_csrf()
{
    return '<input type="hidden" name="csrf" value="' . e(token_csrf()) . '">';
}

function verificar_csrf()
{
    iniciar_sesion();
    $enviado = (string) ($_POST['csrf'] ?? '');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $enviado)) {
        http_response_code(400);
        exit('El formulario expiró. Vuelve atrás, recarga la página e inténtalo de nuevo.');
    }
}

function es_post()
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

// ---------- Mensajes que se muestran una vez en la página siguiente ----------

function avisar($tipo, $texto)
{
    iniciar_sesion();
    $_SESSION['avisos'][] = ['tipo' => $tipo, 'texto' => $texto];
}

function tomar_avisos()
{
    iniciar_sesion();
    $avisos = $_SESSION['avisos'] ?? [];
    unset($_SESSION['avisos']);
    return $avisos;
}

// ---------- Permisos ----------

// Rol del usuario en un hogar: 'titular', 'familiar' o null si no pertenece
function rol_en_hogar($bd, $usuario_id, $hogar_id)
{
    $fila = consultar_fila(
        $bd,
        'SELECT rol FROM miembros_hogar WHERE usuario_id = ? AND hogar_id = ?',
        'ii',
        [$usuario_id, $hogar_id]
    );
    return $fila ? $fila['rol'] : null;
}

// El equipo con su hogar, solo si el usuario pertenece a ese hogar
function dispositivo_del_usuario($bd, $usuario_id, $dispositivo_id)
{
    return consultar_fila(
        $bd,
        'SELECT d.id, d.serial, d.nombre, d.hogar_id, d.vinculado_en, d.ultima_conexion,
                UNIX_TIMESTAMP(d.vinculado_en) AS vinculado_ts,
                h.nombre AS hogar_nombre, h.persona_nombre, h.persona_telefono, m.rol
         FROM dispositivos d
         JOIN hogares h ON h.id = d.hogar_id
         JOIN miembros_hogar m ON m.hogar_id = d.hogar_id AND m.usuario_id = ?
         WHERE d.id = ?',
        'ii',
        [$usuario_id, $dispositivo_id]
    );
}

// ---------- Límite de intentos de inicio de sesión ----------

const MAX_INTENTOS = 5;
const MINUTOS_BLOQUEO = 15;

function ip_cliente()
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function login_bloqueado($bd, $email)
{
    $fila = consultar_fila(
        $bd,
        'SELECT
            SUM(email = ?) AS por_email,
            SUM(ip = ?) AS por_ip
         FROM intentos_login
         WHERE creado_en >= NOW() - INTERVAL ' . MINUTOS_BLOQUEO . ' MINUTE
           AND (email = ? OR ip = ?)',
        'ssss',
        [$email, ip_cliente(), $email, ip_cliente()]
    );
    return (int) ($fila['por_email'] ?? 0) >= MAX_INTENTOS
        || (int) ($fila['por_ip'] ?? 0) >= MAX_INTENTOS * 4;
}

function registrar_intento_fallido($bd, $email)
{
    consultar($bd, 'INSERT INTO intentos_login (email, ip) VALUES (?, ?)', 'ss', [$email, ip_cliente()]);
    consultar($bd, 'DELETE FROM intentos_login WHERE creado_en < NOW() - INTERVAL 1 DAY');
}

// ---------- Límite de códigos de vinculación equivocados ----------

const MAX_INTENTOS_VINCULAR = 10;        // por cuenta, cada MINUTOS_BLOQUEO minutos
const MAX_INTENTOS_VINCULAR_IP = 30;     // por IP (varias cuentas desde la misma red)

function vinculacion_bloqueada($bd, $usuario_id)
{
    $fila = consultar_fila(
        $bd,
        'SELECT SUM(usuario_id = ?) AS por_cuenta, SUM(ip = ?) AS por_ip
         FROM intentos_vinculacion
         WHERE creado_en >= NOW() - INTERVAL ' . MINUTOS_BLOQUEO . ' MINUTE
           AND (usuario_id = ? OR ip = ?)',
        'isis',
        [$usuario_id, ip_cliente(), $usuario_id, ip_cliente()]
    );
    return (int) ($fila['por_cuenta'] ?? 0) >= MAX_INTENTOS_VINCULAR
        || (int) ($fila['por_ip'] ?? 0) >= MAX_INTENTOS_VINCULAR_IP;
}

function registrar_vinculacion_fallida($bd, $usuario_id)
{
    consultar($bd, 'INSERT INTO intentos_vinculacion (usuario_id, ip) VALUES (?, ?)', 'is', [$usuario_id, ip_cliente()]);
    consultar($bd, 'DELETE FROM intentos_vinculacion WHERE creado_en < NOW() - INTERVAL 1 DAY');
}

function limpiar_intentos($bd, $email)
{
    consultar($bd, 'DELETE FROM intentos_login WHERE email = ?', 's', [$email]);
}
