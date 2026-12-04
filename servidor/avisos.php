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

function twilio_configurado()
{
    return TWILIO_SID !== '' && TWILIO_TOKEN !== '' && TWILIO_DESDE !== '';
}

// ---------------------------------------------------------------------
//  Llamadas HTTP (sin extensiones extra: file_get_contents)
// ---------------------------------------------------------------------

// Devuelve [codigo_http, cuerpo].
// Si $datos es un arreglo se envía como JSON; si es una cadena se envía como cuerpo raw.
function peticion_http($url, $metodo = 'GET', $datos = null, $segundos = 10, $cabeceras = [])
{
    $lineas_cabecera = ['User-Agent: alarma-gas'];
    if (is_array($datos)) {
        $lineas_cabecera[] = 'Content-Type: application/json';
        $contenido = json_encode($datos, JSON_UNESCAPED_UNICODE);
    } elseif (is_string($datos)) {
        $contenido = $datos;
    } else {
        $contenido = null;
    }
    foreach ($cabeceras as $cabecera) {
        $lineas_cabecera[] = rtrim((string) $cabecera, "\r\n");
    }
    $opciones = [
        'method'        => $metodo,
        'timeout'       => $segundos,
        'ignore_errors' => true,           // leer también el cuerpo de las respuestas 4xx/5xx
        'header'        => implode("\r\n", $lineas_cabecera) . "\r\n",
    ];
    if ($contenido !== null) {
        $opciones['content'] = $contenido;
    }
    if (function_exists('http_clear_last_response_headers')) {
        http_clear_last_response_headers();
    }
    $cuerpo = @file_get_contents($url, false, stream_context_create(['http' => $opciones]));
    $respuesta_cabeceras = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?: [])
        : ($http_response_header ?? []);
    $codigo = 0;
    foreach ($respuesta_cabeceras as $linea) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linea, $m)) {
            $codigo = (int) $m[1];       // la última línea de estado (tras redirecciones)
        }
    }
    return [$codigo, $cuerpo === false ? '' : $cuerpo];
}

// Limpia bloques <script>/<style> antes de quitar etiquetas HTML (evita guardar código de Google Analytics en el log)
function limpiar_html_respuesta($html)
{
    $sin_scripts = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $html);
    $con_espacios = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6])\b[^>]*>#i', ' ', $sin_scripts ?? (string) $html);
    $texto = strip_tags($con_espacios ?? '');
    $texto = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $texto));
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

// Genera XML TwiML válido en español con pausa y repetición del aviso
function construir_twiml_llamada($texto)
{
    $escapar = static fn($valor) => htmlspecialchars((string) $valor, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mensaje = $escapar(trim((string) $texto));
    $atributos = 'language="' . $escapar(TWILIO_IDIOMA) . '" voice="' . $escapar(TWILIO_VOZ) . '"';

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Response>'
        . '<Say ' . $atributos . '>' . $mensaje . '</Say>'
        . '<Pause length="1"/>'
        . '<Say ' . $atributos . '>Repito el aviso. ' . $mensaje . '</Say>'
        . '</Response>';
}

// Llamada telefónica real con Twilio Programmable Voice API.
// Devuelve [ok, codigo_http, detalle]
function llamar_twilio($telefono, $texto)
{
    if (!twilio_configurado()) {
        return [false, 0, 'Twilio no está configurado (faltan TWILIO_SID, TWILIO_TOKEN o TWILIO_DESDE).'];
    }
    $destino = normalizar_telefono_e164($telefono);
    if ($destino === '') {
        return [false, 400, 'Teléfono de destino inválido (usa formato E.164, por ejemplo +56912345678).'];
    }
    $desde = normalizar_telefono_e164(TWILIO_DESDE);
    if ($desde === '') {
        return [false, 400, 'TWILIO_DESDE no tiene formato E.164 válido (por ejemplo +15551234567).'];
    }

    $url = rtrim(TWILIO_API, '/') . '/Accounts/' . rawurlencode(TWILIO_SID) . '/Calls.json';
    $twiml = construir_twiml_llamada($texto);
    $cabeceras = [
        'Authorization: Basic ' . base64_encode(TWILIO_SID . ':' . TWILIO_TOKEN),
        'Content-Type: application/x-www-form-urlencoded',
    ];

    $enviar = static function (array $parametros) use ($url, $cabeceras) {
        $cuerpo_form = http_build_query($parametros, '', '&', PHP_QUERY_RFC3986);
        [$codigo, $cuerpo] = peticion_http($url, 'POST', $cuerpo_form, 20, $cabeceras);
        return [$codigo, $cuerpo, json_decode($cuerpo, true)];
    };

    if (defined('TWILIO_TWIML_URL') && TWILIO_TWIML_URL !== '') {
        $sep = str_contains(TWILIO_TWIML_URL, '?') ? '&' : '?';
        $url_bin = TWILIO_TWIML_URL . $sep . http_build_query([
            'Texto'  => trim((string) $texto),
            'Voz'    => TWILIO_VOZ,
            'Idioma' => TWILIO_IDIOMA,
        ], '', '&', PHP_QUERY_RFC3986);
        [$codigo, $cuerpo, $respuesta] = $enviar(['To' => $destino, 'From' => $desde, 'Url' => $url_bin]);
    } else {
        [$codigo, $cuerpo, $respuesta] = $enviar(['To' => $destino, 'From' => $desde, 'Twiml' => $twiml]);

        // Las cuentas Trial gratuitas de Twilio bloquean el parámetro "Twiml" inline y exigen "Url".
        // Si Twilio responde con ese bloqueo, se reintenta al instante usando Twimlets Echo.
        $msg_error = strtolower((string) ($respuesta['message'] ?? ''));
        if ($codigo === 400 && (str_contains($msg_error, 'disallowed parameters') || str_contains($msg_error, 'limited parameter access'))) {
            $twiml_cuerpo = (string) preg_replace('/^<\?xml[^>]*\?>\s*/i', '', $twiml);
            $url_echo = 'https://twimlets.com/echo?Twiml=' . rawurlencode($twiml_cuerpo);
            [$codigo, $cuerpo, $respuesta] = $enviar(['To' => $destino, 'From' => $desde, 'Url' => $url_echo]);
        }
    }

    if ($codigo >= 200 && $codigo < 300 && is_array($respuesta)) {
        $sid = (string) ($respuesta['sid'] ?? '');
        return [true, $codigo, $sid !== '' ? 'Twilio SID: ' . $sid : 'Llamada iniciada en Twilio.'];
    }

    if (is_array($respuesta) && !empty($respuesta['message'])) {
        $mensaje = (string) $respuesta['message'];
        if (!empty($respuesta['detail']) && $respuesta['detail'] !== $mensaje) {
            $mensaje .= ' — ' . $respuesta['detail'];
        }
        $prefijo = !empty($respuesta['code']) ? 'Twilio (' . $respuesta['code'] . '): ' : 'Twilio: ';
        return [false, $codigo, mb_substr($prefijo . $mensaje, 0, 240)];
    }

    $resumen = limpiar_html_respuesta($cuerpo);
    $detalle = $codigo === 0
        ? 'Sin respuesta de la API de Twilio (revisa la conexión a internet).'
        : ($resumen !== '' ? "Twilio respondió $codigo: $resumen" : "Twilio respondió HTTP $codigo.");
    return [false, $codigo, mb_substr($detalle, 0, 240)];
}

// Llamada de voz de respaldo por Telegram con CallMeBot cuando Twilio no está configurado.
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
    return [$codigo >= 200 && $codigo < 300, $codigo, mb_substr(limpiar_html_respuesta($cuerpo), 0, 200)];
}

// Formatea un teléfono en bloques cortos para que la síntesis de voz lo dicte con claridad
function telefono_hablado($telefono)
{
    $e164 = normalizar_telefono_e164($telefono);
    if (preg_match('/^\+569(\d{2})(\d{2})(\d{2})(\d{2})$/', $e164, $m) === 1) {
        return "+56 9 {$m[1]} {$m[2]} {$m[3]} {$m[4]}";
    }
    if ($e164 !== '') {
        return '+' . trim(chunk_split(substr($e164, 1), 2, ' '));
    }
    return trim((string) preg_replace('/\s+/u', ' ', (string) $telefono));
}

// Guion hablado de emergencia para llamadas telefónicas de alerta de gas
function construir_guion_llamada($equipo, $datos = [], $hora = null)
{
    $hogar = trim((string) ($equipo['hogar_nombre'] ?? 'tu hogar'));
    $detector = trim((string) ($equipo['nombre'] ?? ''));
    if ($detector === '') {
        $detector = 'detector principal';
    }
    $hora_texto = trim((string) ($hora ?? ''));
    if ($hora_texto === '') {
        $hora_texto = date('H:i');
    }

    $gas = (int) round((float) ($datos['gas'] ?? 0));
    $umbral = (int) round((float) ($datos['umbral'] ?? 0));
    $temp = $datos['temperatura'] ?? $datos['temp'] ?? null;

    $partes = [];
    $partes[] = "Atención. Alerta de emergencia por fuga de gas en {$hogar}, detector ubicado en {$detector}, a las {$hora_texto} horas.";

    $lectura = "El nivel de gas detectado es {$gas}, superando el umbral configurado de {$umbral}";
    if ($temp !== null && $temp !== '') {
        $temp_num = round((float) $temp, 1);
        $temp_hablada = ((float) (int) $temp_num === $temp_num)
            ? (string) (int) $temp_num
            : str_replace('.', ' coma ', number_format($temp_num, 1, '.', ''));
        $lectura .= ", con una temperatura ambiente de {$temp_hablada} grados Celsius";
    }
    $partes[] = $lectura . '.';

    $persona_nombre = trim((string) ($equipo['persona_nombre'] ?? ''));
    $persona_telefono = trim((string) ($equipo['persona_telefono'] ?? ''));
    if ($persona_nombre !== '' && $persona_telefono !== '') {
        $partes[] = "Contacto del hogar: {$persona_nombre}, teléfono " . telefono_hablado($persona_telefono) . '.';
    } elseif ($persona_nombre !== '') {
        $partes[] = "Contacto del hogar: {$persona_nombre}.";
    } elseif ($persona_telefono !== '') {
        $partes[] = 'Teléfono de contacto del hogar: ' . telefono_hablado($persona_telefono) . '.';
    }

    if (trim((string) ($equipo['movilidad'] ?? '')) !== '' || trim((string) ($equipo['info_emergencia'] ?? '')) !== '') {
        $partes[] = 'La información de emergencia de la persona está en el mensaje de Telegram y en la plataforma.';
    }

    $partes[] = 'Instrucciones de seguridad: abrir puertas y ventanas de inmediato, no encender luces, interruptores ni fuego, cerrar la llave de paso del gas solo si es seguro hacerlo, y si nadie responde o la fuga continúa, llamar a Bomberos al 132.';

    return implode(' ', $partes);
}

// Guion hablado para el botón "Probar la llamada" desde el Perfil del usuario
function construir_guion_prueba($nombre = '')
{
    $saludo = trim((string) $nombre);
    $inicio = $saludo !== '' ? "Hola {$saludo}." : 'Hola.';
    return "{$inicio} Esta es una llamada de prueba para comprobar que funciona correctamente el sistema de llamadas de emergencia de Alarma de Gas. "
        . 'Cuando un sensor detecte una fuga de gas sobre el umbral en alguno de tus hogares, recibirás automáticamente una llamada a este número con la ubicación del detector, el nivel de gas registrado y las instrucciones de seguridad.';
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

function registrar_notificacion($bd, $usuario_id, $canal, $texto, $estado, $error = null)
{
    consultar(
        $bd,
        'INSERT INTO notificaciones (usuario_id, canal, texto, estado, intentos, error, enviado_en)
         VALUES (?, ?, ?, ?, 1, ?, IF(? = \'enviada\', NOW(), NULL))',
        'isssss',
        [
            $usuario_id,
            $canal,
            mb_substr($texto, 0, 1500),
            $estado,
            $error === null ? null : mb_substr($error, 0, 255),
            $estado,
        ]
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
const EVENTOS_SIEMPRE = ['alarma', 'gas_normal', 'alarma_cortada', 'desconexion', 'conexion'];

// Quién vive ahí y lo que necesita saber quien acuda (P16). Solo movilidad e información clave:
// alergias, medicamentos y notas de emergencia nunca salen de la plataforma (Telegram es un tercero).
function bloque_persona_alerta($equipo)
{
    $lineas = [];
    if (trim((string) ($equipo['persona_nombre'] ?? '')) !== '') {
        $lineas[] = '👤 Persona en casa: <b>' . h($equipo['persona_nombre']) . '</b>';
    }
    if (trim((string) ($equipo['movilidad'] ?? '')) !== '') {
        $lineas[] = 'Movilidad: ' . h($equipo['movilidad']);
    }
    if (trim((string) ($equipo['info_emergencia'] ?? '')) !== '') {
        $lineas[] = 'Importante: ' . h(preg_replace('/\s+/u', ' ', $equipo['info_emergencia']));
    }
    return $lineas ? "\n" . implode("\n", $lineas) . "\n" : '';
}

// Enlace a la ficha completa: pide iniciar sesión y solo la ven los miembros del hogar
function enlace_ficha_emergencia($equipo)
{
    return url_base() !== '' ? "\nFicha de emergencia: " . url_base() . '/persona.php?hogar=' . (int) $equipo['hogar_id'] : '';
}

// Pone en la cola los avisos de un evento para todos los miembros del hogar del equipo
function avisar_evento($bd, $serial, $tipo, $datos = [])
{
    $equipo = consultar_fila(
        $bd,
        'SELECT d.id, d.nombre, d.hogar_id, h.nombre AS hogar_nombre, h.persona_nombre, h.persona_telefono,
                p.movilidad, p.info_emergencia
         FROM dispositivos d JOIN hogares h ON h.id = d.hogar_id
         LEFT JOIN personas_cuidadas p ON p.hogar_id = h.id
         WHERE d.serial = ?',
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
            . 'El detector marca gas sobre el umbral (nivel ' . numero($datos['gas'] ?? 0) . '; alerta desde ' . numero($datos['umbral'] ?? 0) . ") a las $hora.\n"
            . bloque_persona_alerta($equipo) . "\n"
            . 'Si hay alguien en casa: abrir puertas y ventanas, no encender luces ni fuego y cerrar la llave del gas si es seguro. '
            . 'Si no responde, llamar a Bomberos (132).';
        if ($equipo['persona_telefono']) {
            $texto .= "\nLlamar a " . h($equipo['persona_nombre'] ?: 'la casa') . ': ' . h($equipo['persona_telefono']);
        }
        $texto .= enlace_ficha_emergencia($equipo);
        if (empty($datos['sin_llamada'])) {
            $llamada = twilio_configurado()
                ? construir_guion_llamada($equipo, $datos, $hora)
                : 'Alerta de gas en ' . $equipo['hogar_nombre'] . ', ' . $equipo['nombre']
                    . '. El detector marca gas sobre el umbral. Revisa Telegram ahora.';
        }
    } elseif ($tipo === 'gas_normal') {
        $duracion = isset($datos['minutos']) ? ' La alerta duró ' . $datos['minutos'] . ' min.' : '';
        $texto = '✅ <b>Gas normalizado</b> en ' . h($lugar) . " a las $hora." . $duracion;
    } elseif ($tipo === 'alarma_cortada') {
        $duracion = isset($datos['minutos']) ? ' (la alerta llevaba ' . $datos['minutos'] . ' min)' : '';
        $texto = '⚠️ <b>Alerta sin confirmar</b> en ' . h($lugar) . ": el detector se reinició a las $hora durante una alerta de gas" . $duracion . '. '
            . 'Está calentando el sensor unos 2 minutos y volverá a avisar si el gas sigue alto. Si hay alguien en casa, que revise.'
            . "\n" . bloque_persona_alerta($equipo) . enlace_ficha_emergencia($equipo);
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
    $usa_twilio = twilio_configurado();
    $miembros = consultar_todas(
        $bd,
        'SELECT u.id, u.telefono, u.telegram_chat_id, u.telegram_usuario, u.aviso_informativo, u.aviso_llamada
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
        if ($llamada !== null && (int) $miembro['aviso_llamada'] === 1) {
            $destino_listo = $usa_twilio
                ? normalizar_telefono_e164($miembro['telefono']) !== ''
                : !empty($miembro['telegram_usuario']);
            if ($destino_listo) {
                encolar($bd, (int) $miembro['id'], 'llamada', $llamada);
                $total++;
            }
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
