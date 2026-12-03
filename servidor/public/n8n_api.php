<?php
// =====================================================================
//  n8n_api.php - Endpoint JSON seguro para flujos de automatización e IA en n8n
//
//  Autenticación: cabecera  X-Api-Key: <N8N_API_TOKEN>  (o X-Token: <WEBHOOK_TOKEN>)
//
//  Acciones soportadas (GET o POST JSON):
//   - accion=consulta   (chat_id | email | usuario_id, pregunta, enviar_telegram=0|1)
//   - accion=eventos    (chat_id | email | usuario_id, tipo=reinicio|alarma|desconexion|todos, limite=5)
//   - accion=lecturas   (chat_id | email | usuario_id, limite=5)
//   - accion=estado     (chat_id | email | usuario_id)
//   - accion=enviar_telegram (chat_id | email | usuario_id, texto)
// =====================================================================

require_once __DIR__ . '/../asistente.php';

$token_esperado = N8N_API_TOKEN !== '' ? N8N_API_TOKEN : WEBHOOK_TOKEN;
$token_recibido = (string) ($_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_X_TOKEN'] ?? '');

if ($token_esperado === '' || $token_esperado === 'CAMBIA_ESTO' || !hash_equals($token_esperado, $token_recibido)) {
    responder_json(['ok' => false, 'error' => 'Clave X-Api-Key inválida o no autorizada.'], 401);
}

$cuerpo = json_decode(file_get_contents('php://input'), true);
$param = is_array($cuerpo) ? array_merge($_GET, $cuerpo) : $_GET;
$accion = strtolower(trim((string) ($param['accion'] ?? 'consulta')));

function resolver_usuario_n8n($bd, $param)
{
    if (!empty($param['usuario_id'])) {
        return consultar_fila($bd, 'SELECT id, nombre, email, telegram_chat_id FROM usuarios WHERE id = ?', 'i', [(int) $param['usuario_id']]);
    }
    if (!empty($param['chat_id'])) {
        return consultar_fila($bd, 'SELECT id, nombre, email, telegram_chat_id FROM usuarios WHERE telegram_chat_id = ?', 'i', [(int) $param['chat_id']]);
    }
    if (!empty($param['email'])) {
        return consultar_fila($bd, 'SELECT id, nombre, email, telegram_chat_id FROM usuarios WHERE email = ?', 's', [mb_strtolower(trim((string) $param['email']))]);
    }
    return null;
}

try {
    $bd = conectar_bd();
    $cuenta = resolver_usuario_n8n($bd, $param);

    if (!$cuenta) {
        responder_json([
            'ok'    => false,
            'error' => 'Cuenta no encontrada o ese chat de Telegram aún no está vinculado en Perfil.',
        ], 404);
    }
    $uid = (int) $cuenta['id'];

    if ($accion === 'eventos' || $accion === 'reinicios') {
        $tipo_req = $accion === 'reinicios' ? 'reinicio' : strtolower(trim((string) ($param['tipo'] ?? 'todos')));
        $mapa_tipos = [
            'reinicio'    => ['reinicio'],
            'reinicios'   => ['reinicio'],
            'alarma'      => ['alarma', 'gas_normal', 'alarma_cortada'],
            'alertas'     => ['alarma', 'gas_normal', 'alarma_cortada'],
            'desconexion' => ['desconexion', 'conexion'],
            'cortes'      => ['desconexion', 'conexion'],
        ];
        $tipos = $mapa_tipos[$tipo_req] ?? null;
        $limite = max(1, min(25, (int) ($param['limite'] ?? 5)));
        $filtro = trim((string) ($param['equipo'] ?? ''));

        $eventos = consultar_eventos_usuario($bd, $uid, $tipos, $limite, $filtro);
        $texto_html = texto_eventos_usuario($bd, $uid, $tipos, $limite, $tipo_req === 'reinicio' ? "Últimos $limite registros de reinicio" : "Últimos $limite eventos");

        responder_json([
            'ok'         => true,
            'usuario'    => ['id' => $uid, 'nombre' => $cuenta['nombre'], 'email' => $cuenta['email']],
            'tipo'       => $tipo_req,
            'total'      => count($eventos),
            'eventos'    => $eventos,
            'texto_html' => $texto_html,
        ]);
    }

    if ($accion === 'lecturas') {
        $limite = max(1, min(20, (int) ($param['limite'] ?? 5)));
        $lecturas = consultar_lecturas_usuario($bd, $uid, $limite);
        responder_json([
            'ok'         => true,
            'usuario'    => ['id' => $uid, 'nombre' => $cuenta['nombre']],
            'total'      => count($lecturas),
            'lecturas'   => $lecturas,
            'texto_html' => texto_ultimas_lecturas($bd, $uid, $limite),
        ]);
    }

    if ($accion === 'estado') {
        $hogares = hogares_con_equipos($bd, $uid)['hogares'];
        responder_json([
            'ok'         => true,
            'usuario'    => ['id' => $uid, 'nombre' => $cuenta['nombre']],
            'hogares'    => $hogares,
            'texto_html' => texto_estado($bd, $uid),
        ]);
    }

    if ($accion === 'enviar_telegram') {
        $texto = trim((string) ($param['texto'] ?? ''));
        if ($texto === '') {
            responder_json(['ok' => false, 'error' => 'Falta el campo texto.'], 400);
        }
        if ($cuenta['telegram_chat_id'] === null) {
            responder_json(['ok' => false, 'error' => 'El usuario no tiene Telegram conectado.'], 400);
        }
        if (telegram_configurado()) {
            $res = enviar_telegram((int) $cuenta['telegram_chat_id'], $texto);
            $ok_envio = !empty($res['ok']);
            registrar_notificacion($bd, $uid, 'telegram', $texto, $ok_envio ? 'enviada' : 'fallida');
            responder_json(['ok' => $ok_envio]);
        }
        encolar($bd, $uid, 'telegram', $texto);
        responder_json(['ok' => true, 'en_cola' => true]);
    }

    // Acción por defecto: consulta en lenguaje natural
    $pregunta = trim((string) ($param['pregunta'] ?? '/estado'));
    $respuesta_html = responder_consulta_asistente($bd, $uid, $pregunta, 'n8n');
    $enviado = false;
    if (!empty($param['enviar_telegram']) && $cuenta['telegram_chat_id'] !== null) {
        if (telegram_configurado()) {
            $res = enviar_telegram((int) $cuenta['telegram_chat_id'], $respuesta_html);
            $enviado = !empty($res['ok']);
        } else {
            encolar($bd, $uid, 'telegram', $respuesta_html);
            $enviado = true;
        }
    }

    responder_json([
        'ok'               => true,
        'respuesta_html'   => $respuesta_html,
        'parrafos'         => html_telegram_a_parrafos($respuesta_html),
        'enviado_telegram' => $enviado,
    ]);
} catch (mysqli_sql_exception $error) {
    registrar_error('n8n_api', $error);
    responder_json(['ok' => false, 'error' => 'Error de base de datos.'], 500);
}
