<?php
// =====================================================================
//  emqx_acl.php - EMQX pregunta aquí qué tópicos puede usar un cliente.
//
//  Configuración en EMQX (Access Control > Authorization > HTTP Server):
//    POST http://127.0.0.1/emqx_acl.php
//    Cabecera X-Token = el token de /root/alarma-gas-credenciales.txt
//    Cuerpo {"username": "${username}", "topic": "${topic}", "action": "${action}"}
//
//  Un equipo registrado solo puede publicar en alarma-gas/<su serial>/telemetria.
//  Cualquier otro usuario (por ejemplo "tester") recibe ignore y EMQX
//  aplica sus reglas normales.
// =====================================================================

require_once __DIR__ . '/../funciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !es_local()) {
    responder_json(['ok' => false, 'error' => 'Solo EMQX en esta misma máquina puede usar este endpoint.'], 403);
}
if (!hash_equals(WEBHOOK_TOKEN, $_SERVER['HTTP_X_TOKEN'] ?? '')) {
    responder_json(['ok' => false, 'error' => 'Token inválido.'], 401);
}

$cuerpo = json_decode(file_get_contents('php://input'), true);
$usuario = is_array($cuerpo) ? (string) ($cuerpo['username'] ?? '') : '';
$topico = is_array($cuerpo) ? (string) ($cuerpo['topic'] ?? '') : '';
$accion = is_array($cuerpo) ? (string) ($cuerpo['action'] ?? '') : '';

if (!dispositivo_valido($usuario)) {
    responder_json(['result' => 'ignore']);
}

try {
    $bd = conectar_bd();
    $equipo = consultar_fila($bd, 'SELECT id FROM dispositivos WHERE serial = ?', 's', [$usuario]);
} catch (mysqli_sql_exception $error) {
    registrar_error('emqx_acl', $error);
    responder_json(['result' => 'deny']);
}

if (!$equipo) {
    responder_json(['result' => 'ignore']);
}

$permitido = $accion === 'publish' && $topico === 'alarma-gas/' . $usuario . '/telemetria';
responder_json(['result' => $permitido ? 'allow' : 'deny']);
