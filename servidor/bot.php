<?php
// =====================================================================
//  bot.php - Servicio en segundo plano del bot de Telegram
//
//  Lo instala servidor/telegram.sh como servicio "alarma-gas-bot".
//  En un ciclo que nunca termina:
//   1. Lee los mensajes que la gente le escribe al bot (/start, /estado...)
//   2. Envía los avisos pendientes de la tabla "notificaciones"
//   3. Revisa si algún equipo dejó de enviar datos
//   4. Manda el resumen diario a la hora que eligió cada persona
//   5. Soporte en vivo: reenvía los mensajes de la web y devuelve las respuestas
//   6. Una vez al día borra las lecturas de más de DIAS_LECTURAS días
//
//  Probarlo a mano:  php servidor/bot.php      (Ctrl+C para salir)
//  Ver su registro:  sudo journalctl -u alarma-gas-bot -f
// =====================================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/avisos.php';
require_once __DIR__ . '/asistente.php';

const MINUTOS_TOKEN = 30;           // vigencia del enlace de conexión
const MAX_INTENTOS_ENVIO = 3;
const MAX_LLAMADAS_POR_VUELTA = 3;  // el resto espera a la vuelta siguiente, después de Telegram

function registro($texto)
{
    echo date('Y-m-d H:i:s') . ' ' . $texto . PHP_EOL;
}

// ---------------------------------------------------------------------
//  1. Mensajes recibidos
// ---------------------------------------------------------------------

function texto_ayuda()
{
    return texto_ayuda_comandos();
}

function procesar_mensaje($bd, $mensaje)
{
    $chat = $mensaje['chat'] ?? [];
    if ((int) SOPORTE_CHAT_ID !== 0 && (int) ($chat['id'] ?? 0) === (int) SOPORTE_CHAT_ID
        && isset($mensaje['reply_to_message']) && respuesta_soporte($bd, $mensaje)) {
        return;
    }
    if (($chat['type'] ?? '') !== 'private' || !isset($chat['id'])) {
        return;                                       // solo conversaciones directas con el bot
    }
    $chat_id = (int) $chat['id'];
    $texto = trim((string) ($mensaje['text'] ?? ''));
    $partes = preg_split('/\s+/', $texto, 2);
    $comando = strtolower(preg_replace('/@.*$/', '', $partes[0] ?? ''));   // "/estado@MiBot" -> "/estado"
    $argumento = trim($partes[1] ?? '');

    $cuenta = consultar_fila($bd, 'SELECT id, nombre FROM usuarios WHERE telegram_chat_id = ?', 'i', [$chat_id]);

    if ($comando === '/start') {
        if ($argumento === '') {
            enviar_telegram($chat_id, $cuenta
                ? 'Hola, ' . h($cuenta['nombre']) . ". Ya estás conectado.\n\n" . texto_ayuda()
                : "Hola. Para recibir los avisos de tu detector de gas, entra a la plataforma, abre <b>Perfil</b> y toca <b>Conectar Telegram</b>.");
            return;
        }
        $usuario = consultar_fila(
            $bd,
            'SELECT id, nombre, telegram_usuario FROM usuarios
             WHERE telegram_token = ? AND telegram_token_creado >= NOW() - INTERVAL ? MINUTE',
            'si',
            [substr($argumento, 0, 16), MINUTOS_TOKEN]
        );
        if (!$usuario) {
            enviar_telegram($chat_id, 'Ese enlace ya no sirve (dura ' . MINUTOS_TOKEN . ' minutos y se usa una sola vez). Genera uno nuevo en Perfil.');
            return;
        }
        // Un chat de Telegram queda conectado a una sola cuenta
        consultar($bd, 'UPDATE usuarios SET telegram_chat_id = NULL WHERE telegram_chat_id = ? AND id <> ?', 'ii', [$chat_id, $usuario['id']]);
        $alias = isset($mensaje['from']['username']) ? '@' . $mensaje['from']['username'] : null;
        consultar(
            $bd,
            'UPDATE usuarios SET telegram_chat_id = ?, telegram_token = NULL, telegram_token_creado = NULL,
                    telegram_usuario = COALESCE(telegram_usuario, ?)
             WHERE id = ?',
            'isi',
            [$chat_id, $alias, $usuario['id']]
        );
        registro("cuenta {$usuario['id']} conectó Telegram");
        enviar_telegram($chat_id, '✅ Listo, ' . h($usuario['nombre']) . ". Desde ahora te avisaré aquí si un detector de tus hogares encuentra gas o pierde la conexión.\n\n" . texto_ayuda());
        return;
    }

    if (!$cuenta) {
        enviar_telegram($chat_id, 'Este chat no está conectado a ninguna cuenta. Entra a la plataforma, abre <b>Perfil</b> y toca <b>Conectar Telegram</b>.');
        return;
    }
    $uid = (int) $cuenta['id'];

    if ($comando === '/desconectar') {
        consultar($bd, 'UPDATE usuarios SET telegram_chat_id = NULL WHERE id = ?', 'i', [$uid]);
        registro("cuenta $uid desconectó Telegram");
        enviar_telegram($chat_id, 'Listo, ya no recibirás avisos aquí. Puedes volver a conectarte desde Perfil.');
    } else {
        enviar_telegram($chat_id, responder_consulta_asistente($bd, $uid, $texto, 'telegram'));
    }
}

// ---------------------------------------------------------------------
//  2. Cola de avisos
// ---------------------------------------------------------------------

function marcar($bd, $id, $estado, $error = null)
{
    consultar(
        $bd,
        'UPDATE notificaciones SET estado = ?, error = ?, enviado_en = IF(? = \'enviada\', NOW(), NULL) WHERE id = ?',
        'sssi',
        [$estado, $error === null ? null : mb_substr($error, 0, 255), $estado, $id]
    );
}

function reintentar($bd, $fila, $error, $segundos = null)
{
    $intentos = (int) $fila['intentos'] + 1;
    if ($intentos >= MAX_INTENTOS_ENVIO) {
        marcar($bd, (int) $fila['id'], 'fallida', $error);
        registro("aviso {$fila['id']} falló: $error");
        return;
    }
    consultar(
        $bd,
        'UPDATE notificaciones SET intentos = ?, error = ?, enviar_desde = NOW() + INTERVAL ? SECOND WHERE id = ?',
        'isii',
        [$intentos, mb_substr($error, 0, 255), $segundos ?? 20 * $intentos, $fila['id']]
    );
}

function enviar_pendientes($bd)
{
    // Un aviso viejo ya no sirve (por ejemplo, si el bot estuvo detenido): una llamada
    // por una alerta de hace media hora confunde más de lo que ayuda.
    consultar(
        $bd,
        'UPDATE notificaciones SET estado = \'fallida\', error = \'Venció sin enviarse (el bot estuvo detenido).\'
         WHERE estado = \'pendiente\'
           AND ((canal = \'llamada\' AND creado_en < NOW() - INTERVAL 10 MINUTE)
             OR (canal = \'telegram\' AND creado_en < NOW() - INTERVAL 12 HOUR))'
    );
    // Primero todos los mensajes de Telegram y después unas pocas llamadas: una llamada puede
    // tardar hasta 20-30 s y no debe atrasar los mensajes de los demás familiares. Las llamadas
    // que quedan se hacen en las vueltas siguientes del ciclo, después de revisar Telegram otra vez.
    $pendientes = function ($canal, $limite) use ($bd) {
        return consultar_todas(
            $bd,
            'SELECT n.id, n.canal, n.texto, n.intentos, u.telefono, u.telegram_chat_id, u.telegram_usuario, u.id AS usuario_id
             FROM notificaciones n JOIN usuarios u ON u.id = n.usuario_id
             WHERE n.estado = \'pendiente\' AND n.canal = ? AND n.enviar_desde <= NOW()
             ORDER BY n.id LIMIT ?',
            'si',
            [$canal, $limite]
        );
    };
    $filas = array_merge($pendientes('telegram', 20), $pendientes('llamada', MAX_LLAMADAS_POR_VUELTA));
    $usa_twilio = twilio_configurado();
    foreach ($filas as $fila) {
        $id = (int) $fila['id'];

        if ($fila['canal'] === 'telegram') {
            if ($fila['telegram_chat_id'] === null) {
                marcar($bd, $id, 'fallida', 'La cuenta desconectó Telegram.');
                continue;
            }
            $respuesta = enviar_telegram((int) $fila['telegram_chat_id'], $fila['texto']);
            if (!empty($respuesta['ok'])) {
                marcar($bd, $id, 'enviada');
            } elseif (($respuesta['error_code'] ?? 0) === 403) {
                // La persona bloqueó o borró el bot: se deja de intentar
                consultar($bd, 'UPDATE usuarios SET telegram_chat_id = NULL WHERE id = ?', 'i', [$fila['usuario_id']]);
                marcar($bd, $id, 'fallida', 'La persona bloqueó el bot.');
                registro("cuenta {$fila['usuario_id']} bloqueó el bot; se desconecta");
            } elseif (($respuesta['error_code'] ?? 0) === 429) {
                reintentar($bd, $fila, 'Telegram pidió esperar.', (int) ($respuesta['parameters']['retry_after'] ?? 5));
            } else {
                reintentar($bd, $fila, $respuesta['description'] ?? 'Sin respuesta de Telegram.');
            }
        } elseif ($usa_twilio) {
            $destino = normalizar_telefono_e164($fila['telefono']);
            if ($destino === '') {
                marcar($bd, $id, 'fallida', 'Falta un teléfono válido (+569...) en Perfil.');
                continue;
            }
            [$ok, $codigo, $detalle] = llamar_twilio($destino, $fila['texto']);
            if ($ok) {
                marcar($bd, $id, 'enviada', $detalle);
                registro("llamada {$id} a {$destino} iniciada ({$detalle})");
            } elseif (in_array($codigo, [400, 401, 403, 404], true)) {
                // Errores permanentes de configuración o número no verificado en trial: no reintentar
                marcar($bd, $id, 'fallida', $detalle);
                registro("llamada {$id} a {$destino} rechazada ($codigo): $detalle");
            } else {
                // Errores temporales (429, 5xx o fallo de red 0): reintentar
                reintentar($bd, $fila, $detalle);
            }
        } else {
            if (!$fila['telegram_usuario']) {
                marcar($bd, $id, 'fallida', 'Falta el @usuario de Telegram para llamar.');
                continue;
            }
            [$ok, $codigo, $detalle] = llamar($fila['telegram_usuario'], $fila['texto']);
            if ($ok) {
                marcar($bd, $id, 'enviada', $detalle !== '' ? 'CallMeBot: ' . $detalle : null);
                registro("llamada {$id} a {$fila['telegram_usuario']} pedida");
            } else {
                reintentar($bd, $fila, "CallMeBot respondió $codigo: $detalle", 60);
            }
        }
    }
}

// ---------------------------------------------------------------------
//  Soporte en vivo: mensajes de la web -> chat SOPORTE_CHAT_ID, y las
//  respuestas ("Responder" sobre un mensaje) -> de vuelta a la web
// ---------------------------------------------------------------------

function enviar_soporte($bd)
{
    $filas = consultar_todas(
        $bd,
        'SELECT s.id, s.texto, u.nombre, u.email, d.nombre AS equipo, d.serial
         FROM soporte_mensajes s
         JOIN usuarios u ON u.id = s.usuario_id
         LEFT JOIN dispositivos d ON d.id = s.dispositivo_id
         WHERE s.estado = \'pendiente\' AND s.de = \'usuario\'
         ORDER BY s.id LIMIT 20'
    );
    foreach ($filas as $fila) {
        $texto = '💬 <b>Soporte</b> · ' . h($fila['nombre']) . ' (' . h($fila['email']) . ')'
            . ($fila['serial'] !== null ? "\nEquipo: " . h($fila['equipo'] ?? '') . ' (' . h($fila['serial']) . ')' : '')
            . "\n\n" . h($fila['texto'])
            . "\n\n<i>Usa «Responder» sobre este mensaje para contestarle.</i>";
        $respuesta = enviar_telegram(SOPORTE_CHAT_ID, $texto);
        if (!empty($respuesta['ok'])) {
            consultar(
                $bd,
                'UPDATE soporte_mensajes SET estado = \'enviado\', telegram_msg_id = ? WHERE id = ?',
                'ii',
                [(int) $respuesta['result']['message_id'], $fila['id']]
            );
        } elseif (in_array($respuesta['error_code'] ?? 0, [400, 403], true)) {
            // SOPORTE_CHAT_ID mal puesto o el bot fue sacado del grupo: no se reintenta para siempre
            consultar($bd, 'UPDATE soporte_mensajes SET estado = \'fallido\' WHERE id = ?', 'i', [$fila['id']]);
            registro("soporte {$fila['id']} falló: " . ($respuesta['description'] ?? ''));
        } else {
            registro("soporte {$fila['id']} se reintentará: " . ($respuesta['description'] ?? 'sin respuesta'));
            return;                       // Telegram no responde o pidió esperar: sigue en la próxima vuelta
        }
    }
}

// Devuelve true si el mensaje era una respuesta a un mensaje de soporte
function respuesta_soporte($bd, $mensaje)
{
    $original = consultar_fila(
        $bd,
        'SELECT usuario_id FROM soporte_mensajes WHERE telegram_msg_id = ? AND de = \'usuario\' LIMIT 1',
        'i',
        [(int) ($mensaje['reply_to_message']['message_id'] ?? 0)]
    );
    if (!$original) {
        return false;
    }
    $texto = trim((string) ($mensaje['text'] ?? ''));
    if ($texto === '') {
        enviar_telegram(SOPORTE_CHAT_ID, 'Solo se pueden enviar textos al chat de soporte.');
        return true;
    }
    consultar(
        $bd,
        'INSERT INTO soporte_mensajes (usuario_id, de, texto, estado) VALUES (?, \'soporte\', ?, \'enviado\')',
        'is',
        [$original['usuario_id'], mb_substr($texto, 0, 1000)]
    );
    registro("soporte respondió a la cuenta {$original['usuario_id']}");
    return true;
}

// ---------------------------------------------------------------------
//  3. Equipos que dejaron de enviar datos
// ---------------------------------------------------------------------

function revisar_desconexiones($bd)
{
    // Solo equipos vinculados que enviaron datos después de vincularse, y no hace más de un día
    $equipos = consultar_todas(
        $bd,
        'SELECT id, serial, UNIX_TIMESTAMP(ultima_conexion) AS ultima_ts FROM dispositivos
         WHERE hogar_id IS NOT NULL AND desconectado = 0
           AND ultima_conexion >= vinculado_en
           AND ultima_conexion < NOW() - INTERVAL ? MINUTE
           AND ultima_conexion > NOW() - INTERVAL 1 DAY',
        'i',
        [MINUTOS_DESCONEXION]
    );
    foreach ($equipos as $equipo) {
        // El UPDATE condicionado evita avisar dos veces si hay dos procesos
        if (consultar($bd, 'UPDATE dispositivos SET desconectado = 1 WHERE id = ? AND desconectado = 0', 'i', [$equipo['id']]) !== 1) {
            continue;
        }
        $desde = date('H:i', (int) $equipo['ultima_ts']);
        consultar(
            $bd,
            'INSERT INTO eventos (dispositivo, tipo, detalle) VALUES (?, \'desconexion\', ?)',
            'ss',
            [$equipo['serial'], 'Sin datos desde las ' . $desde . ' (corte de luz o de WiFi).']
        );
        $n = avisar_evento($bd, $equipo['serial'], 'desconexion', ['desde' => $desde]);
        registro("equipo {$equipo['serial']} sin conexión desde $desde ($n avisos)");
    }
}

// ---------------------------------------------------------------------
//  4. Resumen diario
// ---------------------------------------------------------------------

function enviar_resumenes($bd)
{
    $hoy = date('Y-m-d');
    $usuarios = consultar_todas(
        $bd,
        'SELECT id FROM usuarios
         WHERE telegram_chat_id IS NOT NULL AND aviso_resumen = 1 AND resumen_hora = ?
           AND (resumen_enviado IS NULL OR resumen_enviado < ?)',
        'is',
        [(int) date('G'), $hoy]
    );
    foreach ($usuarios as $u) {
        consultar($bd, 'UPDATE usuarios SET resumen_enviado = ? WHERE id = ?', 'si', [$hoy, $u['id']]);
        $texto = texto_resumen($bd, (int) $u['id']);
        if ($texto !== null) {
            encolar($bd, (int) $u['id'], 'telegram', $texto . "\n\nPuedes cambiar la hora o desactivar este resumen en Perfil.");
        }
    }
}

// ---------------------------------------------------------------------
//  6. Limpieza de lecturas antiguas
// ---------------------------------------------------------------------

// Borra las lecturas de más de DIAS_LECTURAS días en tandas pequeñas, para no bloquear la
// tabla ni atrasar los avisos. Devuelve true si terminó, false si quedan filas por borrar.
function limpiar_lecturas_antiguas($bd)
{
    $total = 0;
    for ($tanda = 0; $tanda < 20; $tanda++) {
        $borradas = consultar(
            $bd,
            'DELETE FROM lecturas WHERE registrado_en < NOW() - INTERVAL ? DAY ORDER BY registrado_en LIMIT 5000',
            'i',
            [DIAS_LECTURAS]
        );
        $total += $borradas;
        if ($borradas < 5000) {
            if ($total > 0) {
                registro("limpieza: $total lecturas de más de " . DIAS_LECTURAS . ' días borradas');
            }
            return true;
        }
    }
    registro("limpieza: $total lecturas borradas, quedan más (sigue en un minuto)");
    return false;
}

// ---------------------------------------------------------------------
//  Ciclo principal
// ---------------------------------------------------------------------

$canales_activos = [];
if (telegram_configurado()) {
    $canales_activos[] = 'Telegram @' . TELEGRAM_BOT;
}
if (twilio_configurado()) {
    $canales_activos[] = 'llamadas Twilio (' . TWILIO_DESDE . ')';
}
registro('Bot iniciado' . ($canales_activos ? ' con ' . implode(' y ', $canales_activos) : ' sin Telegram ni Twilio (solo revisa desconexiones)'));
if (telegram_configurado()) {
    telegram('deleteWebhook');          // getUpdates no funciona si hay un webhook configurado
}

$bd = null;
$offset = 0;
$ultima_revision = 0;
$ultimo_resumen = 0;
$proxima_limpieza = 0;

while (true) {
    try {
        if ($bd === null) {
            $bd = conectar_bd();
        }

        if (telegram_configurado()) {
            // Espera hasta 2 s por mensajes nuevos (long polling); así la cola se revisa seguido
            $respuesta = telegram('getUpdates', ['offset' => $offset, 'timeout' => 2, 'allowed_updates' => ['message']], 15);
            if ($respuesta === null || empty($respuesta['ok'])) {
                registro('getUpdates falló: ' . ($respuesta['description'] ?? 'sin respuesta'));
                sleep(5);
            } else {
                foreach ($respuesta['result'] as $actualizacion) {
                    $offset = (int) $actualizacion['update_id'] + 1;
                    if (isset($actualizacion['message'])) {
                        procesar_mensaje($bd, $actualizacion['message']);
                    }
                }
            }
            enviar_pendientes($bd);
            if ((int) SOPORTE_CHAT_ID !== 0) {
                enviar_soporte($bd);
            }
        } elseif (twilio_configurado()) {
            enviar_pendientes($bd);
            sleep(2);
        } else {
            sleep(5);
        }

        if (time() - $ultima_revision >= 30) {
            revisar_desconexiones($bd);
            $ultima_revision = time();
        }
        if (telegram_configurado() && time() - $ultimo_resumen >= 60) {
            enviar_resumenes($bd);
            $ultimo_resumen = time();
        }
        if (time() >= $proxima_limpieza) {
            // Una vez al día; si quedó trabajo pendiente, sigue en un minuto
            $proxima_limpieza = time() + (limpiar_lecturas_antiguas($bd) ? 86400 : 60);
        }
    } catch (Throwable $error) {
        registro('Error: ' . $error->getMessage());
        $bd = null;                     // se reconecta en la siguiente vuelta
        sleep(5);
    }
}
