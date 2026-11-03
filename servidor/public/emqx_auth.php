<?php
// =====================================================================
//  emqx_auth.php - EMQX pregunta aquí si un equipo puede conectarse.
//
//  Configuración en EMQX (Access Control > Authentication > HTTP Server):
//    POST http://127.0.0.1/emqx_auth.php
//    Cabecera X-Token = el token de /root/alarma-gas-credenciales.txt
//    Cuerpo {"username": "${username}", "password": "${password}"}
//
//  Respuestas: allow (equipo y clave correctos), deny (equipo con clave
//  incorrecta) o ignore (no es un equipo: EMQX prueba el siguiente
//  método, por ejemplo la base interna con el usuario "tester").
// =====================================================================

require_once __DIR__ . '/../funciones.php';

function responder_emqx($resultado)
{
    responder_json(['result' => $resultado, 'is_superuser' => false]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !es_local()) {
    responder_json(['ok' => false, 'error' => 'Solo EMQX en esta misma máquina puede usar este endpoint.'], 403);
}
if (!hash_equals(WEBHOOK_TOKEN, $_SERVER['HTTP_X_TOKEN'] ?? '')) {
    responder_json(['ok' => false, 'error' => 'Token inválido.'], 401);
}

$cuerpo = json_decode(file_get_contents('php://input'), true);
$usuario = is_array($cuerpo) ? (string) ($cuerpo['username'] ?? '') : '';
$clave = is_array($cuerpo) ? (string) ($cuerpo['password'] ?? '') : '';

if (!dispositivo_valido($usuario)) {
    responder_emqx('ignore');
}

try {
    $bd = conectar_bd();
    $equipo = consultar_fila($bd, 'SELECT mqtt_clave_hash FROM dispositivos WHERE serial = ?', 's', [$usuario]);
} catch (mysqli_sql_exception $error) {
    registrar_error('emqx_auth', $error);
    responder_emqx('ignore');
}

if (!$equipo) {
    responder_emqx('ignore');
}
responder_emqx(password_verify($clave, $equipo['mqtt_clave_hash']) ? 'allow' : 'deny');
