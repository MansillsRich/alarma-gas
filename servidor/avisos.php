<?php
// =====================================================================
//  avisos.php - Mensajes de Telegram y llamadas de voz
//
//  ingest.php y bot.php ponen los avisos en la tabla "notificaciones";
//  bot.php (servicio en segundo plano) los envía. Así la recepción de
//  datos nunca espera a Telegram.
// =====================================================================

require_once __DIR__ . '/funciones.php';
require_once __DIR__ . '/equipos.php';

function telegram_configurado()
{
    return TELEGRAM_TOKEN !== '';
}

// ---------------------------------------------------------------------
//  Llamadas HTTP (sin extensiones extra: file_get_contents)
// ---------------------------------------------------------------------

// Devuelve [codigo_http, cuerpo]
function peticion_http($url, $metodo = 'GET', $json = null, $segundos = 10)
{
    $opciones = [
        'method'        => $metodo,
        'timeout'       => $segundos,
        'ignore_errors' => true,           // leer también el cuerpo de las respuestas 4xx/5xx
        'header'        => "User-Agent: alarma-gas\r\n",
    ];
    if ($json !== null) {
        $opciones['header'] .= "Content-Type: application/json\r\n";
        $opciones['content'] = json_encode($json, JSON_UNESCAPED_UNICODE);
    }
    $cuerpo = @file_get_contents($url, false, stream_context_create(['http' => $opciones]));
    $codigo = 0;
    foreach ($http_response_header ?? [] as $linea) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linea, $m)) {
            $codigo = (int) $m[1];       // la última línea de estado (tras redirecciones)
        }
    }
    return [$codigo, $cuerpo === false ? '' : $cuerpo];
}

// Llama a un método de la API de Telegram. Devuelve el arreglo decodificado o null.
function telegram($metodo, $parametros = [], $segundos = 10)
{
    if (!telegram_configurado()) {
        return null;
    }
    [, $cuerpo] = peticion_http(TELEGRAM_API . '/bot' . TELEGRAM_TOKEN . '/' . $metodo, 'POST', $parametros, $segundos);
    $respuesta = json_decode($cuerpo, true);
    return is_array($respuesta) ? $respuesta : null;
}

function enviar_telegram($chat_id, $texto)
{
    return telegram('sendMessage', [
        'chat_id'                  => $chat_id,
        'text'                     => $texto,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    ]);
}

// Llamada de voz por Telegram con CallMeBot (servicio gratuito para uso personal).
// La persona debe autorizarlo antes en https://t.me/CallMeBot_txtbot
function llamar($usuario_telegram, $texto)
{
    $url = CALLMEBOT_API . '?' . http_build_query([
        'user' => $usuario_telegram,
        'text' => mb_substr($texto, 0, 250),
        'lang' => CALLMEBOT_VOZ,
        'rpt'  => 2,
        'cc'   => 'missed',
    ]);
    [$codigo, $cuerpo] = peticion_http($url, 'GET', null, 30);
    return [$codigo >= 200 && $codigo < 300, $codigo, mb_substr(trim(strip_tags($cuerpo)), 0, 200)];
}

// ---------------------------------------------------------------------
//  Cola
// ---------------------------------------------------------------------

function encolar($bd, $usuario_id, $canal, $texto)
{
    consultar(
        $bd,
        'INSERT INTO notificaciones (usuario_id, canal, texto) VALUES (?, ?, ?)',
        'iss',
        [$usuario_id, $canal, mb_substr($texto, 0, 1500)]
    );
}

function h($texto)
{
    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function numero($valor)
{
    return number_format((float) $valor, 0, ',', '.');
}

// Las alertas y su cierre llegan siempre a quien tenga Telegram conectado.
// Los reinicios solo a quien activó los avisos informativos.
const EVENTOS_SIEMPRE = ['alarma', 'gas_normal', 'desconexion', 'conexion'];

// Pone en la cola los avisos de un evento para todos los miembros del hogar del equipo
function avisar_evento($bd, $serial, $tipo, $datos = [])
{
    $equipo = consultar_fila(
        $bd,
        'SELECT d.id, d.nombre, d.hogar_id, h.nombre AS hogar_nombre, h.persona_nombre, h.persona_telefono
         FROM dispositivos d JOIN hogares h ON h.id = d.hogar_id WHERE d.serial = ?',
        's',
        [$serial]
    );
    if (!$equipo) {
        return 0;                       // equipo sin hogar: nadie a quien avisar
    }

    $lugar = $equipo['hogar_nombre'] . ' · ' . $equipo['nombre'];
    $hora = date('H:i');
    $enlace = url_base() !== '' ? "\n\nVer en la plataforma: " . url_base() . '/dispositivo.php?id=' . $equipo['id'] : '';
    $llamada = null;

    if ($tipo === 'alarma') {
        $texto = "⚠️ <b>ALERTA DE GAS</b>\n<b>" . h($lugar) . "</b>\n"
            . 'El detector marca gas sobre el umbral (nivel ' . numero($datos['gas'] ?? 0) . '; alerta desde ' . numero($datos['umbral'] ?? 0) . ") a las $hora.\n\n"
            . 'Si hay alguien en casa: abrir puertas y ventanas, no encender luces ni fuego y cerrar la llave del gas si es seguro. '
            . 'Si no responde, llamar a Bomberos (132).';
        if ($equipo['persona_telefono']) {
            $texto .= "\nLlamar a " . h($equipo['persona_nombre'] ?: 'la casa') . ': ' . h($equipo['persona_telefono']);
        }
        if (empty($datos['sin_llamada'])) {
            $llamada = 'Alerta de gas en ' . $equipo['hogar_nombre'] . ', ' . $equipo['nombre']
                . '. El detector marca gas sobre el umbral. Revisa Telegram ahora.';
        }
    } elseif ($tipo === 'gas_normal') {
        $duracion = isset($datos['minutos']) ? ' La alerta duró ' . $datos['minutos'] . ' min.' : '';
        $texto = '✅ <b>Gas normalizado</b> en ' . h($lugar) . " a las $hora." . $duracion;
    } elseif ($tipo === 'reinicio') {
        $texto = '🔄 El detector de ' . h($lugar) . " se reinició a las $hora (posible corte de luz). Está calentando el sensor.";
    } elseif ($tipo === 'desconexion') {
        $texto = '📵 <b>Detector sin conexión</b>: ' . h($lugar) . ' no envía datos desde las '
            . h($datos['desde'] ?? $hora) . '. Revisa que tenga corriente y WiFi.';
    } elseif ($tipo === 'conexion') {
        $texto = '📶 El detector de ' . h($lugar) . " volvió a conectarse a las $hora."
            . (!empty($datos['reinicio']) ? ' Se reinició (posible corte de luz), así que primero calentará el sensor.' : '');
    } else {
        return 0;
    }
    $texto .= $enlace;

    $siempre = in_array($tipo, EVENTOS_SIEMPRE, true);
    $miembros = consultar_todas(
        $bd,
        'SELECT u.id, u.telegram_chat_id, u.telegram_usuario, u.aviso_informativo, u.aviso_llamada
         FROM miembros_hogar m JOIN usuarios u ON u.id = m.usuario_id WHERE m.hogar_id = ?',
        'i',
        [$equipo['hogar_id']]
    );
    $total = 0;
    foreach ($miembros as $miembro) {
        if ($miembro['telegram_chat_id'] !== null && ($siempre || (int) $miembro['aviso_informativo'] === 1)) {
            encolar($bd, (int) $miembro['id'], 'telegram', $texto);
            $total++;
        }
        if ($llamada !== null && (int) $miembro['aviso_llamada'] === 1 && $miembro['telegram_usuario']) {
            encolar($bd, (int) $miembro['id'], 'llamada', $llamada);
            $total++;
        }
    }
    return $total;
}

// ---------------------------------------------------------------------
//  Textos para el bot: estado actual y resumen del día
// ---------------------------------------------------------------------

function texto_estado($bd, $usuario_id)
{
    $datos = hogares_con_equipos($bd, $usuario_id);
    if (!$datos['hogares']) {
        return 'Todavía no tienes hogares en la plataforma.';
    }
    $lineas = ['<b>Estado de tus detectores</b> (' . date('H:i') . ')'];
    foreach ($datos['hogares'] as $hogar) {
        $lineas[] = '';
        $lineas[] = '<b>' . h($hogar['nombre']) . '</b>';
        if (!$hogar['equipos']) {
            $lineas[] = 'Sin equipos.';
        }
        foreach ($hogar['equipos'] as $equipo) {
            $icono = ['peligro' => '⚠️', 'normal' => '✅', 'sin-conexion' => '📵', 'calor' => '🌡️'][$equipo['estado']] ?? '•';
            $detalle = $equipo['ts'] === null ? 'sin datos' : 'gas ' . numero($equipo['gas'])
                . ($equipo['temperatura'] !== null ? ', ' . number_format($equipo['temperatura'], 1, ',', '.') . ' °C' : '');
            $lineas[] = $icono . ' ' . h($equipo['nombre']) . ': ' . h($equipo['estado_texto']) . ' (' . $detalle . ')';
        }
    }
    return implode("\n", $lineas);
}

// Resumen del día en curso para todos los equipos del usuario
function texto_resumen($bd, $usuario_id)
{
    $desde = strtotime('today');
    $equipos = consultar_todas(
        $bd,
        'SELECT d.serial, d.nombre, h.nombre AS hogar_nombre, UNIX_TIMESTAMP(d.vinculado_en) AS vinculado_ts
         FROM miembros_hogar m JOIN hogares h ON h.id = m.hogar_id JOIN dispositivos d ON d.hogar_id = h.id
         WHERE m.usuario_id = ? ORDER BY h.nombre, d.nombre',
        'i',
        [$usuario_id]
    );
    if (!$equipos) {
        return null;
    }
    $estado = [];
    foreach (hogares_con_equipos($bd, $usuario_id)['hogares'] as $hogar) {
        foreach ($hogar['equipos'] as $e) {
            $estado[$e['serial']] = $e['estado_texto'];
        }
    }

    $lineas = ['📊 <b>Resumen de hoy</b> (' . date('d/m') . ')'];
    foreach ($equipos as $equipo) {
        $inicio = max($desde, (int) $equipo['vinculado_ts']);
        $lect = consultar_fila(
            $bd,
            'SELECT COUNT(*) AS n, MAX(gas) AS gas_max, MIN(temperatura) AS t_min, MAX(temperatura) AS t_max,
                    AVG(temperatura) AS t_prom, AVG(humedad) AS h_prom
             FROM lecturas WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)',
            'si',
            [$equipo['serial'], $inicio]
        );
        $ev = consultar_fila(
            $bd,
            'SELECT SUM(tipo = \'alarma\') AS alertas, SUM(tipo = \'desconexion\') AS cortes, SUM(tipo = \'reinicio\') AS reinicios
             FROM eventos WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)',
            'si',
            [$equipo['serial'], $inicio]
        );
        $lineas[] = '';
        $lineas[] = '<b>' . h($equipo['hogar_nombre'] . ' · ' . $equipo['nombre']) . '</b>';
        if ((int) $lect['n'] === 0) {
            $lineas[] = 'Sin datos hoy.';
            continue;
        }
        $alertas = (int) $ev['alertas'];
        $lineas[] = 'Alertas de gas: ' . $alertas . ($alertas > 0 ? ' (máximo ' . numero($lect['gas_max']) . ')' : '');
        if ($lect['t_prom'] !== null) {
            $lineas[] = 'Temperatura: ' . number_format((float) $lect['t_min'], 1, ',', '.') . ' a '
                . number_format((float) $lect['t_max'], 1, ',', '.') . ' °C (promedio '
                . number_format((float) $lect['t_prom'], 1, ',', '.') . ')';
        }
        if ($lect['h_prom'] !== null) {
            $lineas[] = 'Humedad promedio: ' . numero($lect['h_prom']) . ' %';
        }
        $lineas[] = 'Desconexiones: ' . (int) $ev['cortes'] . ' · Reinicios: ' . (int) $ev['reinicios'];
        $lineas[] = 'Estado ahora: ' . h($estado[$equipo['serial']] ?? 'Sin datos');
    }
    return implode("\n", $lineas);
}
