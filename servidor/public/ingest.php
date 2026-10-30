<?php
// =====================================================================
//  ingest.php - Recibe cada mensaje MQTT que EMQX reenvía por webhook
//  y lo guarda en la base de datos.
//
//  EMQX (en la misma instancia) hace POST a http://127.0.0.1/ingest.php
//  con un JSON como este (el mensaje de la ESP32 viene como texto en "payload"):
//  {"event":"message.publish","topic":"alarma-gas/esp32-01/telemetria",
//   "clientid":"esp32-01","payload":"{\"gas\":512,...}","timestamp":1730000000000}
// =====================================================================

require_once __DIR__ . '/../funciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder_json(['ok' => false, 'error' => 'Este endpoint solo acepta POST.'], 405);
}

// Solo se aceptan datos que vengan del broker en esta misma máquina.
$ip_origen = $_SERVER['REMOTE_ADDR'] ?? '';
if ($ip_origen !== '127.0.0.1' && $ip_origen !== '::1') {
    responder_json(['ok' => false, 'error' => 'Solo se aceptan datos desde el broker local.'], 403);
}

$token = $_SERVER['HTTP_X_TOKEN'] ?? '';
if (!hash_equals(WEBHOOK_TOKEN, $token)) {
    responder_json(['ok' => false, 'error' => 'Token del webhook inválido.'], 401);
}

$cuerpo = json_decode(file_get_contents('php://input'), true);
if (!is_array($cuerpo)) {
    responder_json(['ok' => false, 'error' => 'El cuerpo no es JSON válido.'], 400);
}

// Si el webhook también envía otros eventos (conexiones, suscripciones), se ignoran.
if (isset($cuerpo['event']) && $cuerpo['event'] !== 'message.publish') {
    responder_json(['ok' => true, 'ignorado' => $cuerpo['event']]);
}

// Mensaje de la ESP32
$datos = $cuerpo;
if (array_key_exists('payload', $cuerpo)) {
    $datos = is_string($cuerpo['payload']) ? json_decode($cuerpo['payload'], true) : $cuerpo['payload'];
}
if (!is_array($datos)) {
    responder_json(['ok' => false, 'error' => 'El mensaje MQTT no es JSON válido.'], 400);
}

// El equipo se identifica por el tópico: alarma-gas/<equipo>/telemetria
$dispositivo = '';
$partes = explode('/', $cuerpo['topic'] ?? '');
if (count($partes) === 3 && $partes[0] === 'alarma-gas' && $partes[2] === 'telemetria') {
    $dispositivo = $partes[1];
}
if (!dispositivo_valido($dispositivo)) {
    responder_json(['ok' => false, 'error' => 'Tópico no válido. Usa alarma-gas/<equipo>/telemetria.'], 400);
}

$gas         = leer_entero($datos['gas'] ?? null, 0, 4095);
$umbral      = leer_entero($datos['umbral'] ?? null, 0, 4095);
$temperatura = leer_decimal($datos['temp'] ?? null, -40, 80);   // rango del DHT22
$humedad     = leer_decimal($datos['hum'] ?? null, 0, 100);
$valvula     = leer_valvula($datos['valvula'] ?? null);
$alarma      = leer_entero($datos['alarma'] ?? null, 0, 1);
$calentando  = leer_entero($datos['calentando'] ?? 0, 0, 1);
$uptime      = leer_entero($datos['uptime'] ?? null, 0, 4294967295);

if ($gas === null || $umbral === null || $valvula === null || $alarma === null) {
    responder_json(['ok' => false, 'error' => 'Faltan campos obligatorios o están fuera de rango: gas, umbral, valvula, alarma.'], 422);
}
if ($calentando === null) {
    $calentando = 0;
}

try {
    $bd = conectar_bd();

    // Estado anterior del equipo, para detectar cambios y registrar eventos
    $consulta = mysqli_prepare($bd, 'SELECT alarma, valvula_cerrada, uptime_s FROM lecturas WHERE dispositivo = ? ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($consulta, 's', $dispositivo);
    mysqli_stmt_execute($consulta);
    $anterior = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);

    $insertar = mysqli_prepare(
        $bd,
        'INSERT INTO lecturas (dispositivo, gas, umbral, temperatura, humedad, valvula_cerrada, alarma, calentando, uptime_s)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    mysqli_stmt_bind_param($insertar, 'siiddiiii', $dispositivo, $gas, $umbral, $temperatura, $humedad, $valvula, $alarma, $calentando, $uptime);
    mysqli_stmt_execute($insertar);
    mysqli_stmt_close($insertar);

    // ---- Eventos para el historial del dashboard ----
    $eventos = [];
    $alarma_antes  = $anterior ? (int) $anterior['alarma'] : 0;
    $valvula_antes = $anterior ? (int) $anterior['valvula_cerrada'] : 0;

    $reinicio = $anterior && $uptime !== null && $anterior['uptime_s'] !== null && $uptime < (int) $anterior['uptime_s'];

    if ($reinicio) {
        // Tras un reinicio el MQ-2 vuelve a calentar, así que no se comparan alarmas con el estado anterior.
        $eventos[] = ['reinicio', 'El equipo se reinició (posible corte de luz). La llave de paso quedó '
            . ($valvula === 1 ? 'cerrada.' : 'abierta.')];
    } elseif ($alarma === 1 && $alarma_antes === 0) {
        $texto = 'Gas sobre el umbral (lectura ' . number_format($gas, 0, ',', '.') . ', umbral ' . number_format($umbral, 0, ',', '.') . ').';
        if ($valvula === 1) {
            $texto .= ' Se cerró la llave de paso.';
        }
        $eventos[] = ['alarma', $texto];
    } elseif ($valvula === 1 && $valvula_antes === 0) {
        $eventos[] = ['valvula_cerrada', 'La llave de paso está cerrada.'];
    }
    if (!$reinicio && $alarma === 0 && $alarma_antes === 1) {
        $eventos[] = ['gas_normal', 'El gas volvió bajo el umbral. La llave sigue cerrada hasta el rearme.'];
    }
    if (!$reinicio && $valvula === 0 && $valvula_antes === 1) {
        $eventos[] = ['rearme', 'Se volvió a abrir la llave de paso con el botón de rearme.'];
    }

    if ($eventos) {
        $registrar = mysqli_prepare($bd, 'INSERT INTO eventos (dispositivo, tipo, detalle, gas) VALUES (?, ?, ?, ?)');
        foreach ($eventos as $evento) {
            mysqli_stmt_bind_param($registrar, 'sssi', $dispositivo, $evento[0], $evento[1], $gas);
            mysqli_stmt_execute($registrar);
        }
        mysqli_stmt_close($registrar);
    }

    mysqli_close($bd);
} catch (mysqli_sql_exception $error) {
    registrar_error('ingest', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo guardar la lectura en la base de datos.'], 500);
}

responder_json(['ok' => true, 'eventos' => count($eventos)]);
