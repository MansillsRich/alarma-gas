<?php
// =====================================================================
//  asistente_api.php - Consultas interactivas desde el Asistente Web
//  con opción de entregar el resultado también en el Bot de Telegram.
// =====================================================================

require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../asistente.php';

if (!es_post()) {
    responder_json(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

$usuario = usuario_actual();
if ($usuario === null) {
    responder_json(['ok' => false, 'error' => 'Inicia sesión para consultar los registros de tus detectores.'], 401);
}

$entrada = json_decode(file_get_contents('php://input'), true);
if (!is_array($entrada)) {
    responder_json(['ok' => false, 'error' => 'Solicitud JSON inválida.'], 400);
}

iniciar_sesion();
$csrf = (string) ($entrada['csrf'] ?? '');
if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
    responder_json(['ok' => false, 'error' => 'La sesión de la página cambió. Recarga la página.'], 400);
}

$pregunta = trim((string) ($entrada['pregunta'] ?? ''));
if ($pregunta === '' || mb_strlen($pregunta) > 500) {
    responder_json(['ok' => false, 'error' => 'Escribe una consulta de hasta 500 caracteres.'], 400);
}

$pedir_telegram = !empty($entrada['enviar_telegram'])
    || preg_match('/\b(en|por|a mi)\s+telegram\b/iu', $pregunta) === 1;

try {
    $bd = conectar_bd();
    $uid = (int) $usuario['id'];
    $respuesta_html = responder_consulta_asistente($bd, $uid, $pregunta, 'web');
    $parrafos = html_telegram_a_parrafos($respuesta_html);

    $enviado_tg = false;
    $nota_tg = null;

    if ($pedir_telegram) {
        $fila_u = consultar_fila($bd, 'SELECT telegram_chat_id FROM usuarios WHERE id = ?', 'i', [$uid]);
        $chat_id = $fila_u['telegram_chat_id'] ?? null;

        if ($chat_id === null) {
            $nota_tg = 'Para recibir este reporte también en tu celular, conecta tu cuenta de Telegram desde Perfil.';
        } elseif (telegram_configurado()) {
            $res = enviar_telegram((int) $chat_id, $respuesta_html);
            if (!empty($res['ok'])) {
                registrar_notificacion($bd, $uid, 'telegram', $respuesta_html, 'enviada');
                $enviado_tg = true;
                $nota_tg = '📲 También te enviamos este reporte a tu chat de Telegram.';
            } else {
                encolar($bd, $uid, 'telegram', $respuesta_html);
                $enviado_tg = true;
                $nota_tg = '📲 Dejamos este reporte en cola para enviarlo a tu Telegram.';
            }
        } else {
            encolar($bd, $uid, 'telegram', $respuesta_html);
            $enviado_tg = true;
            $nota_tg = '📲 Guardado en la cola de Telegram (se entregará apenas el bot esté activo).';
        }
    }

    responder_json([
        'ok'               => true,
        'parrafos'         => $parrafos,
        'enviado_telegram' => $enviado_tg,
        'nota_telegram'    => $nota_tg,
    ]);
} catch (mysqli_sql_exception $error) {
    registrar_error('asistente_api', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo consultar la base de datos.'], 500);
}
