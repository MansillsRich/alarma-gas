<?php
// =====================================================================
//  ingest.php - Recibe cada mensaje MQTT que EMQX reenvía por webhook
//  y lo guarda en la base de datos.
//
//  EMQX (en la misma instancia) hace POST a http://127.0.0.1/ingest.php
//  con un JSON como este (el mensaje de la ESP32 viene como texto en "payload"):
//  {"event":"message.publish","topic":"alarma-gas/esp32-01/telemetria",
//   "clientid":"esp32-01","payload":"{\"gas\":512,...}","timestamp":1730000000000}
//
//  Solo se guardan datos de equipos registrados en el panel de administración.
// =====================================================================

require_once __DIR__ . '/../avisos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder_json(['ok' => false, 'error' => 'Este endpoint solo acepta POST.'], 405);
}

// Solo se aceptan datos que vengan del broker en esta misma máquina.
if (!es_local()) {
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

// El equipo se identifica por el tópico: alarma-gas/<serial>/telemetria
$serial = '';
$partes = explode('/', $cuerpo['topic'] ?? '');
if (count($partes) === 3 && $partes[0] === 'alarma-gas' && $partes[2] === 'telemetria') {
    $serial = $partes[1];
}
if (!dispositivo_valido($serial)) {
    responder_json(['ok' => false, 'error' => 'Tópico no válido. Usa alarma-gas/<equipo>/telemetria.'], 400);
}

$gas         = leer_entero($datos['gas'] ?? null, 0, 4095);
$umbral      = leer_entero($datos['umbral'] ?? null, 0, 4095);
$temperatura = leer_decimal($datos['temp'] ?? null, -40, 80);
$humedad     = leer_decimal($datos['hum'] ?? null, 0, 100);
$alarma      = leer_entero($datos['alarma'] ?? null, 0, 1);
$calentando  = leer_entero($datos['calentando'] ?? 0, 0, 1);
$uptime      = leer_entero($datos['uptime'] ?? null, 0, 4294967295);
$rssi        = leer_entero($datos['rssi'] ?? null, -127, 0);

if ($gas === null || $umbral === null || $alarma === null) {
    responder_json(['ok' => false, 'error' => 'Faltan campos obligatorios o están fuera de rango: gas, umbral, alarma.'], 422);
}
if ($calentando === null) {
    $calentando = 0;
}

try {
    $bd = conectar_bd();

    $equipo = consultar_fila($bd, 'SELECT id, desconectado FROM dispositivos WHERE serial = ?', 's', [$serial]);
    if (!$equipo) {
        responder_json(['ok' => false, 'error' => 'Equipo no registrado. Regístralo en el panel de administración.'], 404);
    }
    consultar($bd, 'UPDATE dispositivos SET ultima_conexion = NOW(), desconectado = 0 WHERE id = ?', 'i', [$equipo['id']]);

    // Estado anterior del equipo, para detectar cambios y registrar eventos
    $anterior = consultar_fila(
        $bd,
        'SELECT alarma, uptime_s FROM lecturas WHERE dispositivo = ? ORDER BY id DESC LIMIT 1',
        's',
        [$serial]
    );

    consultar(
        $bd,
        'INSERT INTO lecturas (dispositivo, gas, umbral, temperatura, humedad, alarma, calentando, uptime_s, rssi)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'siiddiiii',
        [$serial, $gas, $umbral, $temperatura, $humedad, $alarma, $calentando, $uptime, $rssi]
    );

    // ---- Eventos para el historial del dashboard ----
    $eventos = [];
    $alarma_antes = $anterior ? (int) $anterior['alarma'] : 0;
    $reinicio = $anterior && $uptime !== null && $anterior['uptime_s'] !== null && $uptime < (int) $anterior['uptime_s'];
    $volvio = (int) $equipo['desconectado'] === 1;     // bot.php avisó que estaba sin conexión

    if ($volvio) {
        $eventos[] = ['conexion', 'El equipo volvió a enviar datos.'];
    }
    if ($reinicio) {
        // Tras un reinicio el MQ-2 vuelve a calentar, así que no se comparan alertas con el estado anterior.
        $eventos[] = ['reinicio', 'El equipo se reinició (posible corte de luz o desconexión).'];
        if ($alarma_antes === 1) {
            // La alerta en curso se corta con el reinicio: se cierra aquí para que no quede abierta
            // para siempre. Si el gas sigue alto, el equipo vuelve a alertar al terminar de calentar.
            $eventos[] = ['alarma_cortada', 'El equipo se reinició durante una alerta de gas. Si el gas sigue alto, volverá a alertar al terminar el calentamiento.'];
        }
    } elseif ($alarma === 1 && $alarma_antes === 0) {
        $eventos[] = ['alarma', 'Gas sobre el umbral (lectura ' . number_format($gas, 0, ',', '.')
            . ', umbral ' . number_format($umbral, 0, ',', '.') . ').'];
    } elseif ($alarma === 0 && $alarma_antes === 1) {
        $eventos[] = ['gas_normal', 'El gas volvió a un nivel normal.'];
    }

    foreach ($eventos as $evento) {
        $tipo = $evento[0];
        $datos_aviso = ['gas' => $gas, 'umbral' => $umbral, 'temperatura' => $temperatura];

        if ($tipo === 'alarma') {
            // Antirrebote si el gas sube y baja seguido: 1 min con Twilio, 10 min con CallMeBot
            $minutos_espera_llamada = twilio_configurado() ? 1 : 10;
            $reciente = consultar_fila(
                $bd,
                'SELECT COUNT(*) AS n FROM eventos WHERE dispositivo = ? AND tipo = \'alarma\' AND registrado_en >= NOW() - INTERVAL ? MINUTE',
                'si',
                [$serial, $minutos_espera_llamada]
            );
            $datos_aviso['sin_llamada'] = (int) $reciente['n'] > 0;
        } elseif ($tipo === 'gas_normal' || $tipo === 'alarma_cortada') {
            $inicio = consultar_fila(
                $bd,
                'SELECT TIMESTAMPDIFF(MINUTE, registrado_en, NOW()) AS minutos FROM eventos
                 WHERE dispositivo = ? AND tipo = \'alarma\' ORDER BY id DESC LIMIT 1',
                's',
                [$serial]
            );
            if ($inicio) {
                $datos_aviso['minutos'] = max(1, (int) $inicio['minutos']);
            }
        } elseif ($tipo === 'conexion') {
            $datos_aviso['reinicio'] = $reinicio;
        }

        consultar(
            $bd,
            'INSERT INTO eventos (dispositivo, tipo, detalle, gas) VALUES (?, ?, ?, ?)',
            'sssi',
            [$serial, $tipo, $evento[1], $gas]
        );

        // Avisos por Telegram (los envía bot.php). Si el equipo vuelve tras un corte,
        // el aviso de reconexión ya cuenta el reinicio y no se manda otro.
        if (!($tipo === 'reinicio' && $volvio)) {
            avisar_evento($bd, $serial, $tipo, $datos_aviso);
        }
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('ingest', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo guardar la lectura en la base de datos.'], 500);
}

responder_json(['ok' => true, 'eventos' => count($eventos)]);
