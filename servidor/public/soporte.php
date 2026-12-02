<?php
// =====================================================================
//  soporte.php - Soporte en vivo (pestaña "Soporte en vivo" de Michi)
//
//  GET  soporte.php?desde=0    -> últimos mensajes de la conversación
//  GET  soporte.php?desde=42   -> solo los mensajes nuevos (id > 42)
//  POST soporte.php            -> csrf, texto, dispositivo: nuevo mensaje
//                                 (o un comando /estado, /resumen, /ayuda: se responde al tiro)
//  bot.php envía los mensajes a Telegram y guarda las respuestas.
// =====================================================================

require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../avisos.php';

const LARGO_MENSAJE = 1000;
const MENSAJES_POR_MINUTO = 5;

$usuario = usuario_actual();
if ($usuario === null) {
    responder_json(['ok' => false, 'error' => 'Inicia sesión para escribir a soporte.'], 401);
}
if ((int) SOPORTE_CHAT_ID === 0) {
    responder_json(['ok' => false, 'error' => 'El soporte en vivo no está disponible.'], 503);
}
$uid = (int) $usuario['id'];

try {
    $bd = conectar_bd();

    if (es_post()) {
        verificar_csrf();
        $texto = trim((string) ($_POST['texto'] ?? ''));     // se mantienen los saltos de línea
        if ($texto === '' || mb_strlen($texto) > LARGO_MENSAJE) {
            responder_json(['ok' => false, 'error' => 'Escribe un mensaje de hasta ' . LARGO_MENSAJE . ' caracteres.'], 400);
        }
        // Comandos del bot de Telegram: se responden aquí mismo y no se envían a soporte
        if ($texto[0] === '/') {
            $comando = strtolower(strtok($texto, " \n"));
            if ($comando === '/estado') {
                $respuesta = texto_estado($bd, $uid);
            } elseif ($comando === '/resumen') {
                $respuesta = texto_resumen($bd, $uid) ?? 'Todavía no tienes equipos en tus hogares.';
            } else {
                $respuesta = "Comandos:\n/estado - estado actual de tus detectores\n"
                    . "/resumen - resumen de hoy (alertas, temperatura, humedad)\n/ayuda - esta lista\n\n"
                    . 'Cualquier otro mensaje le llega al equipo de soporte.';
            }
            // Los textos vienen en HTML para Telegram (<b>, &lt;...): aquí se muestran como texto plano
            responder_json(['ok' => true, 'comando' => $texto, 'respuesta' => html_entity_decode(strip_tags($respuesta), ENT_QUOTES, 'UTF-8')]);
        }
        $recientes = consultar_fila(
            $bd,
            'SELECT COUNT(*) AS n FROM soporte_mensajes
             WHERE usuario_id = ? AND de = \'usuario\' AND creado_en >= NOW() - INTERVAL 1 MINUTE',
            'i',
            [$uid]
        );
        if ((int) $recientes['n'] >= MENSAJES_POR_MINUTO) {
            responder_json(['ok' => false, 'error' => 'Enviaste muchos mensajes seguidos. Espera un minuto.'], 429);
        }
        // El equipo solo se guarda si pertenece a un hogar del usuario
        $equipo = dispositivo_del_usuario($bd, $uid, (int) ($_POST['dispositivo'] ?? 0));
        consultar(
            $bd,
            'INSERT INTO soporte_mensajes (usuario_id, dispositivo_id, de, texto) VALUES (?, ?, \'usuario\', ?)',
            'iis',
            [$uid, $equipo ? (int) $equipo['id'] : null, $texto]
        );
        responder_json(['ok' => true]);
    }

    session_write_close();
    $filas = consultar_todas(
        $bd,
        'SELECT id, de, texto, UNIX_TIMESTAMP(creado_en) AS ts FROM soporte_mensajes
         WHERE usuario_id = ? AND id > ? ORDER BY id DESC LIMIT 50',
        'ii',
        [$uid, max(0, (int) ($_GET['desde'] ?? 0))]
    );
    $mensajes = [];
    foreach (array_reverse($filas) as $fila) {
        $mensajes[] = ['id' => (int) $fila['id'], 'de' => $fila['de'], 'texto' => $fila['texto'], 'ts' => (int) $fila['ts']];
    }
    responder_json(['ok' => true, 'mensajes' => $mensajes]);
} catch (mysqli_sql_exception $error) {
    registrar_error('soporte', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo leer la base de datos.'], 500);
}
