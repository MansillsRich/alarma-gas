<?php
// =====================================================================
//  Funciones compartidas: conexión a la base de datos, respuestas JSON,
//  validaciones y utilidades para las páginas.
//  Este archivo está fuera de public/, así que no es accesible por web.
// =====================================================================

if (!defined('OMITIR_CONFIG')) {
    if (!file_exists(__DIR__ . '/config.php')) {
        http_response_code(500);
        exit('Falta servidor/config.php. Ejecuta instalar.sh o copia config.ejemplo.php como config.php.');
    }
    require_once __DIR__ . '/config.php';
}

// Valores por defecto para un config.php creado con una versión anterior
if (!defined('NOMBRE_SITIO')) {
    define('NOMBRE_SITIO', 'GasSafe');
}
if (!defined('SEGUNDOS_SIN_DATOS')) {
    define('SEGUNDOS_SIN_DATOS', 10);
}
if (!defined('TEMP_ALERTA')) {
    define('TEMP_ALERTA', 40);
}
if (!defined('REGISTRO_ABIERTO')) {
    define('REGISTRO_ABIERTO', true);
}
if (!defined('ZONA_HORARIA')) {
    define('ZONA_HORARIA', 'America/Santiago');
}
if (!defined('MAX_MIEMBROS_HOGAR')) {
    define('MAX_MIEMBROS_HOGAR', 6);    // titular + 5 familiares
}
date_default_timezone_set(ZONA_HORARIA);

// Telegram y llamadas (los configura servidor/telegram.sh)
if (!defined('TELEGRAM_TOKEN')) {
    define('TELEGRAM_TOKEN', '');
}
if (!defined('TELEGRAM_BOT')) {
    define('TELEGRAM_BOT', '');          // nombre del bot sin @, por ejemplo AlarmaGasUCTBot
}
if (!defined('TELEGRAM_API')) {
    define('TELEGRAM_API', 'https://api.telegram.org');
}
if (!defined('CALLMEBOT_API')) {
    define('CALLMEBOT_API', 'https://api.callmebot.com/start.php');
}
if (!defined('CALLMEBOT_VOZ')) {
    define('CALLMEBOT_VOZ', 'es-US-Standard-A');
}
if (!defined('TWILIO_SID')) {
    define('TWILIO_SID', '');
}
if (!defined('TWILIO_TOKEN')) {
    define('TWILIO_TOKEN', '');
}
if (!defined('TWILIO_DESDE')) {
    define('TWILIO_DESDE', '');
}
if (!defined('TWILIO_VOZ')) {
    define('TWILIO_VOZ', 'Polly.Mia');
}
if (!defined('TWILIO_IDIOMA')) {
    define('TWILIO_IDIOMA', 'es-MX');
}
if (!defined('TWILIO_API')) {
    define('TWILIO_API', 'https://api.twilio.com/2010-04-01');
}
if (!defined('TWILIO_TWIML_URL')) {
    define('TWILIO_TWIML_URL', '');      // opcional: URL de un TwiML Bin si no se usa Twiml inline / Twimlets Echo
}
if (!defined('URL_PUBLICA')) {
    define('URL_PUBLICA', '');           // por ejemplo https://alarmagas-uct.duckdns.org
}
if (!defined('MINUTOS_DESCONEXION')) {
    define('MINUTOS_DESCONEXION', 5);    // sin datos por este tiempo -> aviso de desconexión
}
if (!defined('DIAS_LECTURAS')) {
    define('DIAS_LECTURAS', 30);         // bot.php borra las lecturas más antiguas que esto (eventos y avisos se conservan)
}
if (!defined('DIR_FOTOS')) {
    define('DIR_FOTOS', '/var/lib/alarma-gas/fotos');   // fotos de perfil: fuera del repositorio y de public/
}
if (!defined('FOTO_MAX_MB')) {
    define('FOTO_MAX_MB', 8);            // tamaño máximo de la foto que se sube (se guarda reducida)
}
if (!defined('SOPORTE_CHAT_ID')) {
    define('SOPORTE_CHAT_ID', 0);        // chat de Telegram que atiende el soporte en vivo (0 = apagado)
}
if (!defined('GOOGLE_CLIENT_ID')) {
    define('GOOGLE_CLIENT_ID', '');      // OAuth 2.0 Client ID de Google Cloud Console
}
if (!defined('GOOGLE_CLIENT_SECRET')) {
    define('GOOGLE_CLIENT_SECRET', '');  // OAuth 2.0 Client Secret de Google Cloud Console
}
if (!defined('N8N_WEBHOOK_URL')) {
    define('N8N_WEBHOOK_URL', '');       // URL opcional del Webhook de n8n para consultas inteligentes
}
if (!defined('N8N_API_TOKEN')) {
    define('N8N_API_TOKEN', '');         // Token para que n8n consulte n8n_api.php (si está vacío usa WEBHOOK_TOKEN)
}

// Dirección pública del sitio para enlaces que salen de la plataforma (Telegram, etiquetas QR):
// la de config.php o, si no hay, la de la visita actual. Las visitas por 127.0.0.1 (el webhook
// de EMQX, un túnel SSH) no sirven para un enlace público, salvo que se pida $permitir_local.
function url_base($permitir_local = false)
{
    if (URL_PUBLICA !== '') {
        return rtrim(URL_PUBLICA, '/');
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || (!$permitir_local && preg_match('/^(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/', $host) === 1)) {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    return ($https ? 'https://' : 'http://') . $host;
}

function conectar_bd()
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conexion = mysqli_connect(DB_HOST, DB_USUARIO, DB_CLAVE, DB_NOMBRE);
    mysqli_set_charset($conexion, 'utf8mb4');
    return $conexion;
}

// Ejecuta una consulta preparada.
// Devuelve el resultado en un SELECT, o la cantidad de filas afectadas en
// INSERT, UPDATE y DELETE.
// $tipos y $valores siguen el formato de mysqli_stmt_bind_param: 'sis', [...]
function consultar($bd, $sql, $tipos = '', $valores = [])
{
    $sentencia = mysqli_prepare($bd, $sql);
    if ($tipos !== '') {
        mysqli_stmt_bind_param($sentencia, $tipos, ...$valores);
    }
    mysqli_stmt_execute($sentencia);
    $resultado = mysqli_stmt_get_result($sentencia);
    $afectadas = mysqli_stmt_affected_rows($sentencia);
    mysqli_stmt_close($sentencia);
    return $resultado === false ? (int) $afectadas : $resultado;
}

function consultar_fila($bd, $sql, $tipos = '', $valores = [])
{
    $resultado = consultar($bd, $sql, $tipos, $valores);
    return $resultado instanceof mysqli_result ? mysqli_fetch_assoc($resultado) : null;
}

function consultar_todas($bd, $sql, $tipos = '', $valores = [])
{
    $resultado = consultar($bd, $sql, $tipos, $valores);
    return $resultado instanceof mysqli_result ? mysqli_fetch_all($resultado, MYSQLI_ASSOC) : [];
}

function responder_json($datos, $codigo = 200)
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function registrar_error($contexto, $error)
{
    error_log('[alarma-gas] ' . $contexto . ': ' . $error->getMessage());
}

// Escapa texto para mostrarlo en HTML
function e($texto)
{
    return htmlspecialchars((string) $texto, ENT_QUOTES, 'UTF-8');
}

function redirigir($ruta)
{
    header('Location: ' . $ruta);
    exit;
}

function es_local()
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return $ip === '127.0.0.1' || $ip === '::1' || $ip === '::ffff:127.0.0.1';
}

function dispositivo_valido($id)
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,50}$/', $id) === 1;
}

// Devuelve un entero dentro del rango o null si el valor no sirve.
function leer_entero($valor, $minimo, $maximo)
{
    if (is_bool($valor)) {
        return $valor ? 1 : 0;
    }
    if (!is_numeric($valor)) {
        return null;
    }
    $numero = (int) round((float) $valor);
    if ($numero < $minimo || $numero > $maximo) {
        return null;
    }
    return $numero;
}

// Devuelve un decimal con 1 cifra dentro del rango, o null (dato ausente o fuera de rango).
function leer_decimal($valor, $minimo, $maximo)
{
    if (!is_numeric($valor)) {
        return null;
    }
    $numero = round((float) $valor, 1);
    if ($numero < $minimo || $numero > $maximo) {
        return null;
    }
    return $numero;
}

// Texto de un formulario: sin espacios a los lados y con largo máximo.
function texto_formulario($clave, $largo_maximo)
{
    $valor = trim((string) ($_POST[$clave] ?? ''));
    $valor = preg_replace('/\s+/u', ' ', $valor);
    return mb_substr($valor, 0, $largo_maximo);
}

function telefono_valido($telefono)
{
    return $telefono === '' || preg_match('/^\+?[0-9 ()-]{6,20}$/', $telefono) === 1;
}

// Limpia espacios, guiones, puntos y paréntesis y valida formato internacional E.164 (+56912345678).
// Si recibe un celular chileno sin signo + (569XXXXXXXX o 9XXXXXXXX), le antepone + o +56.
// Devuelve el teléfono normalizado o '' si no cumple el formato.
function normalizar_telefono_e164($telefono)
{
    $limpio = preg_replace('/[\s().-]+/u', '', trim((string) $telefono));
    if (preg_match('/^569[0-9]{8}$/', $limpio) === 1) {
        $limpio = '+' . $limpio;
    } elseif (preg_match('/^9[0-9]{8}$/', $limpio) === 1) {
        $limpio = '+56' . $limpio;
    }
    if (preg_match('/^\+[1-9][0-9]{7,14}$/', $limpio) !== 1) {
        return '';
    }
    return $limpio;
}

// Enlace tel: con solo dígitos y el signo +
function enlace_telefono($telefono)
{
    return 'tel:' . preg_replace('/[^0-9+]/', '', $telefono);
}

// Código aleatorio sin caracteres que se confunden (0/O, 1/I/L)
function codigo_aleatorio($largo)
{
    $alfabeto = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $codigo = '';
    for ($i = 0; $i < $largo; $i++) {
        $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    return $codigo;
}

// Saca un equipo de su hogar y le da un código de vinculación nuevo, para que el código
// (y el QR) de la caja que tenía el dueño anterior ya no sirva para reclamarlo.
// $hogar_id: solo lo libera si está en ese hogar; null: lo libera esté donde esté.
// Devuelve el código nuevo, o null si el equipo no estaba vinculado (o no en ese hogar).
function liberar_equipo($bd, $dispositivo_id, $hogar_id = null)
{
    for ($intento = 0; $intento < 5; $intento++) {
        $codigo = codigo_aleatorio(8);
        try {
            $liberados = consultar(
                $bd,
                'UPDATE dispositivos SET hogar_id = NULL, nombre = NULL, vinculado_en = NULL, desconectado = 0,
                        codigo_vinculacion = ?
                 WHERE id = ? AND hogar_id IS NOT NULL AND (? IS NULL OR hogar_id = ?)',
                'siii',
                [$codigo, $dispositivo_id, $hogar_id, $hogar_id]
            );
            return $liberados === 1 ? $codigo : null;
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() !== 1062) {      // 1062 = el código aleatorio ya existía
                throw $error;
            }
        }
    }
    throw new RuntimeException('No se pudo generar un código de vinculación único.');
}

// "ab12cd34" -> "AB12-CD34"
function formato_codigo($codigo)
{
    return substr($codigo, 0, 4) . '-' . substr($codigo, 4);
}

// Lo que escribe el usuario ("ab12-cd34", "AB12 CD34") -> "AB12CD34"
function normalizar_codigo($texto)
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));
}
