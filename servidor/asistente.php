<?php
// =====================================================================
//  asistente.php - Motor compartido de consultas entre el Asistente Web,
//  el Bot de Telegram y flujos externos en n8n.
// =====================================================================

require_once __DIR__ . '/avisos.php';

function extraer_limite_consulta($texto, $defecto = 5, $maximo = 20)
{
    if (preg_match('/\b(\d{1,2})\b/u', (string) $texto, $m) === 1) {
        $n = (int) $m[1];
        if ($n >= 1) {
            return min($maximo, $n);
        }
    }
    return $defecto;
}

// Convierte una respuesta HTML pensada para Telegram en lista de párrafos limpios para la web
function html_telegram_a_parrafos($html)
{
    $plano = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $bloques = preg_split("/\n{2,}/u", trim($plano)) ?: [];
    $salida = [];
    foreach ($bloques as $bloque) {
        $limpio = trim($bloque);
        if ($limpio !== '') {
            $salida[] = $limpio;
        }
    }
    return $salida ?: ['Sin información disponible.'];
}

// Consulta eventos reales de los equipos vinculados a los hogares del usuario
function consultar_eventos_usuario($bd, $usuario_id, $tipos = null, $limite = 5, $filtro_equipo = '')
{
    $limite = max(1, min(25, (int) $limite));
    $sql_tipos = '';
    $tipos_param = '';
    $valores = [(int) $usuario_id];

    if (is_array($tipos) && count($tipos) > 0) {
        $marcadores = implode(',', array_fill(0, count($tipos), '?'));
        $sql_tipos = " AND e.tipo IN ($marcadores)";
        $tipos_param .= str_repeat('s', count($tipos));
        foreach ($tipos as $t) {
            $valores[] = (string) $t;
        }
    }

    $sql_equipo = '';
    if ($filtro_equipo !== '') {
        $sql_equipo = ' AND (LOWER(d.nombre) LIKE ? OR LOWER(d.serial) LIKE ? OR LOWER(h.nombre) LIKE ?)';
        $tipos_param .= 'sss';
        $like = '%' . mb_strtolower($filtro_equipo) . '%';
        $valores[] = $like;
        $valores[] = $like;
        $valores[] = $like;
    }

    $valores[] = $limite;
    return consultar_todas(
        $bd,
        "SELECT e.id, e.tipo, e.detalle, UNIX_TIMESTAMP(e.registrado_en) AS ts,
                d.serial, d.nombre AS equipo_nombre, h.nombre AS hogar_nombre
         FROM miembros_hogar m
         JOIN hogares h ON h.id = m.hogar_id
         JOIN dispositivos d ON d.hogar_id = h.id
         JOIN eventos e ON e.dispositivo = d.serial AND e.registrado_en >= d.vinculado_en
         WHERE m.usuario_id = ?{$sql_tipos}{$sql_equipo}
         ORDER BY e.id DESC
         LIMIT ?",
        'i' . $tipos_param . 'i',
        $valores
    );
}

function texto_eventos_usuario($bd, $usuario_id, $tipos = null, $limite = 5, $titulo = 'Últimos eventos')
{
    $tiene_equipos = consultar_fila(
        $bd,
        'SELECT COUNT(*) AS n FROM miembros_hogar m JOIN dispositivos d ON d.hogar_id = m.hogar_id WHERE m.usuario_id = ?',
        'i',
        [(int) $usuario_id]
    );
    if ((int) ($tiene_equipos['n'] ?? 0) === 0) {
        return 'Todavía no tienes detectores vinculados en tus hogares.';
    }

    $filas = consultar_eventos_usuario($bd, $usuario_id, $tipos, $limite);
    if (!$filas) {
        if ($tipos === ['reinicio']) {
            return "🔄 <b>" . h($titulo) . "</b>\nNo se han registrado reinicios en tus detectores desde que fueron activados.";
        }
        if ($tipos === ['alarma', 'gas_normal', 'alarma_cortada']) {
            return "✅ <b>" . h($titulo) . "</b>\nExcelente noticia: no hay alertas de gas registradas en tus detectores.";
        }
        return "📋 <b>" . h($titulo) . "</b>\nNo hay registros de este tipo todavía.";
    }

    $iconos = [
        'alarma'      => '🚨',
        'gas_normal'  => '✅',
        'alarma_cortada' => '⚠️',
        'reinicio'    => '🔄',
        'desconexion' => '📵',
        'conexion'    => '📶',
    ];
    $lineas = ['📋 <b>' . h($titulo) . '</b> (mostrando ' . count($filas) . ')'];
    foreach ($filas as $i => $ev) {
        $ico = $iconos[$ev['tipo']] ?? '•';
        $fecha = date('d/m H:i:s', (int) $ev['ts']);
        $lugar = $ev['hogar_nombre'] . ' · ' . $ev['equipo_nombre'];
        $lineas[] = ($i + 1) . '. ' . $ico . ' <b>' . h($lugar) . '</b> (' . $fecha . ')'
            . "\n   " . h($ev['detalle']);
    }
    return implode("\n", $lineas);
}

function consultar_lecturas_usuario($bd, $usuario_id, $limite = 5)
{
    $limite = max(1, min(20, (int) $limite));
    return consultar_todas(
        $bd,
        'SELECT l.gas, l.umbral, l.temperatura, l.humedad, l.alarma,
                UNIX_TIMESTAMP(l.registrado_en) AS ts,
                d.serial, d.nombre AS equipo_nombre, h.nombre AS hogar_nombre
         FROM miembros_hogar m
         JOIN hogares h ON h.id = m.hogar_id
         JOIN dispositivos d ON d.hogar_id = h.id
         JOIN lecturas l ON l.dispositivo = d.serial AND l.registrado_en >= d.vinculado_en
         WHERE m.usuario_id = ?
         ORDER BY l.id DESC
         LIMIT ?',
        'ii',
        [(int) $usuario_id, $limite]
    );
}

function texto_ultimas_lecturas($bd, $usuario_id, $limite = 5)
{
    $filas = consultar_lecturas_usuario($bd, $usuario_id, $limite);
    if (!$filas) {
        return 'Todavía no hay lecturas registradas en tus detectores.';
    }
    $lineas = ['📡 <b>Últimas ' . count($filas) . ' lecturas recibidas</b>'];
    foreach ($filas as $i => $f) {
        $estado = (int) $f['alarma'] === 1 ? '🚨 ¡GAS!' : '🟢 Seguro';
        $temp = $f['temperatura'] !== null ? number_format((float) $f['temperatura'], 1, ',', '.') . ' °C' : '–';
        $hum = $f['humedad'] !== null ? number_format((float) $f['humedad'], 0, ',', '.') . ' %' : '–';
        $lineas[] = ($i + 1) . '. <b>' . h($f['hogar_nombre'] . ' · ' . $f['equipo_nombre']) . '</b> (' . date('H:i:s', (int) $f['ts']) . ')'
            . "\n   " . $estado . ' (nivel ' . numero($f['gas']) . ') · 🌡️ ' . $temp . ' · 💧 ' . $hum;
    }
    return implode("\n", $lineas);
}

// Si N8N_WEBHOOK_URL está configurado, delega la consulta al flujo inteligente de n8n
// enviándole el contexto real de equipos y eventos del usuario.
function consultar_webhook_n8n($bd, $usuario_id, $pregunta, $origen = 'web')
{
    if (N8N_WEBHOOK_URL === '') {
        return null;
    }
    $u = consultar_fila($bd, 'SELECT id, nombre, email, telegram_chat_id FROM usuarios WHERE id = ?', 'i', [(int) $usuario_id]);
    if (!$u) {
        return null;
    }
    $carga = [
        'origen'            => $origen,
        'pregunta'          => $pregunta,
        'usuario'           => [
            'id'               => (int) $u['id'],
            'nombre'           => $u['nombre'],
            'email'            => $u['email'],
            'telegram_chat_id' => $u['telegram_chat_id'] !== null ? (int) $u['telegram_chat_id'] : null,
        ],
        'hogares'           => hogares_con_equipos($bd, (int) $usuario_id)['hogares'],
        'ultimos_reinicios' => consultar_eventos_usuario($bd, (int) $usuario_id, ['reinicio'], 5),
        'ultimos_eventos'   => consultar_eventos_usuario($bd, (int) $usuario_id, null, 8),
    ];

    $token = N8N_API_TOKEN !== '' ? N8N_API_TOKEN : WEBHOOK_TOKEN;
    [$codigo, $cuerpo] = peticion_http(
        N8N_WEBHOOK_URL,
        'POST',
        $carga,
        10,
        ['X-Api-Key: ' . $token]
    );
    if ($codigo < 200 || $codigo >= 300 || $cuerpo === '') {
        return null;
    }
    $json = json_decode($cuerpo, true);
    if (is_array($json)) {
        foreach (['respuesta', 'output', 'text', 'message'] as $llave) {
            if (!empty($json[$llave]) && is_string($json[$llave])) {
                return trim($json[$llave]);
            }
        }
    }
    return null;
}

function texto_ayuda_comandos()
{
    return "🤖 <b>Asistente GasSafe en Telegram</b>\n"
        . "Puedes usar comandos rápidos o escribirme con tus propias palabras:\n\n"
        . "• <code>/estado</code> — Estado actual de tus detectores\n"
        . "• <code>/reinicios 5</code> — Últimos 5 registros de reinicio\n"
        . "• <code>/alertas 5</code> — Últimas alertas de gas\n"
        . "• <code>/cortes 5</code> — Últimos cortes y reconexiones WiFi\n"
        . "• <code>/eventos 5</code> — Últimos eventos registrados\n"
        . "• <code>/lecturas 5</code> — Últimas mediciones de gas y clima\n"
        . "• <code>/resumen</code> — Resumen estadístico de hoy\n"
        . "• <code>/desconectar</code> — Desvincular este chat\n\n"
        . "💡 <i>Ejemplo: «Dame los últimos 5 registros de reinicio del dispositivo»</i>";
}

// Responde en HTML (compatible con Telegram y convertible a párrafos para el chat web)
function responder_consulta_asistente($bd, $usuario_id, $texto, $origen = 'web')
{
    $limpio = trim((string) $texto);
    if ($limpio === '') {
        return texto_ayuda_comandos();
    }

    $partes = preg_split('/\s+/u', $limpio, 2);
    $primera = mb_strtolower(preg_replace('/@.*$/', '', $partes[0] ?? ''));
    $resto = trim($partes[1] ?? '');
    $limite = extraer_limite_consulta($limpio, 5, 20);

    // 1. Comandos explícitos con barra (/)
    if ($primera === '/estado') {
        return texto_estado($bd, $usuario_id);
    }
    if ($primera === '/resumen') {
        return texto_resumen($bd, $usuario_id) ?? 'Todavía no tienes detectores en tus hogares.';
    }
    if ($primera === '/reinicios' || $primera === '/reinicio') {
        $n = $resto !== '' ? extraer_limite_consulta($resto, 5, 20) : 5;
        return texto_eventos_usuario($bd, $usuario_id, ['reinicio'], $n, "Últimos $n registros de reinicio");
    }
    if ($primera === '/alertas' || $primera === '/fugas') {
        $n = $resto !== '' ? extraer_limite_consulta($resto, 5, 20) : 5;
        return texto_eventos_usuario($bd, $usuario_id, ['alarma', 'gas_normal', 'alarma_cortada'], $n, "Últimas $n alertas de gas");
    }
    if ($primera === '/cortes' || $primera === '/desconexiones') {
        $n = $resto !== '' ? extraer_limite_consulta($resto, 5, 20) : 5;
        return texto_eventos_usuario($bd, $usuario_id, ['desconexion', 'conexion'], $n, "Últimos $n registros de conexión");
    }
    if ($primera === '/eventos' || $primera === '/registros') {
        $n = $resto !== '' ? extraer_limite_consulta($resto, 5, 20) : 5;
        return texto_eventos_usuario($bd, $usuario_id, null, $n, "Últimos $n eventos del detector");
    }
    if ($primera === '/lecturas' || $primera === '/mediciones') {
        $n = $resto !== '' ? extraer_limite_consulta($resto, 5, 20) : 5;
        return texto_ultimas_lecturas($bd, $usuario_id, $n);
    }
    if ($primera === '/ayuda' || $primera === '/help') {
        return texto_ayuda_comandos();
    }

    // 2. Si hay un flujo inteligente en n8n configurado (y la llamada no viene ya desde n8n), consultarlo primero
    if ($origen !== 'n8n') {
        $respuesta_n8n = consultar_webhook_n8n($bd, $usuario_id, $limpio, $origen);
        if ($respuesta_n8n !== null && $respuesta_n8n !== '') {
            return $respuesta_n8n;
        }
    }

    // 3. Intérprete nativo en español para preguntas abiertas
    $minus = mb_strtolower($limpio);

    if (preg_match('/(reinic|apag[oó]|encendi[oó]|corte de luz)/u', $minus) === 1) {
        return texto_eventos_usuario($bd, $usuario_id, ['reinicio'], $limite, "Últimos $limite registros de reinicio");
    }
    if (preg_match('/(alerta|alarma|fuga|peligro)/u', $minus) === 1) {
        return texto_eventos_usuario($bd, $usuario_id, ['alarma', 'gas_normal', 'alarma_cortada'], $limite, "Últimas $limite alertas de gas");
    }
    if (preg_match('/(desconex|sin conex|corte|ca[ií]da|wifi|internet)/u', $minus) === 1) {
        return texto_eventos_usuario($bd, $usuario_id, ['desconexion', 'conexion'], $limite, "Últimos $limite registros de conexión");
    }
    if (preg_match('/(lectura|medici[oó]n|mediciones|valores recientes)/u', $minus) === 1) {
        return texto_ultimas_lecturas($bd, $usuario_id, $limite);
    }
    if (preg_match('/(evento|bit[aá]cora|historial|registro)/u', $minus) === 1) {
        return texto_eventos_usuario($bd, $usuario_id, null, $limite, "Últimos $limite eventos registrados");
    }
    if (preg_match('/(resumen|estad[ií]stica|d[ií]a de hoy)/u', $minus) === 1) {
        return texto_resumen($bd, $usuario_id) ?? 'Todavía no tienes detectores en tus hogares.';
    }
    if (preg_match('/(estado|c[oó]mo est[aá]|temperatura|humedad|calor|fr[ií]o|aire|gas|cocina|casa|hogar)/u', $minus) === 1) {
        return texto_estado($bd, $usuario_id);
    }

    return texto_ayuda_comandos();
}
