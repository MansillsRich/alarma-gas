<?php
// =====================================================================
//  familia.php - Invitaciones familiares y registro de actividad (P16)
//
//  Es independiente de la vinculación de equipos: un equipo se agrega con
//  el código de su caja (vincular.php); una persona se suma a un hogar con
//  una invitación (invitacion.php). Los dos QR llevan a páginas distintas.
//
//  Invitación por QR: token aleatorio de 256 bits que solo existe en el QR;
//  la base de datos guarda su SHA-256. Invitación por correo: va dirigida a
//  una cuenta existente, que la acepta o rechaza desde su panel.
// =====================================================================

require_once __DIR__ . '/sesion.php';

if (!defined('MAX_FAMILIARES')) {
    define('MAX_FAMILIARES', 4);        // familiares además del titular
}
if (!defined('DIAS_INVITACION')) {
    define('DIAS_INVITACION', 7);
}

// Deja constancia de un cambio importante. $detalle nunca lleva información médica.
function registrar_actividad($bd, $hogar_id, $usuario_id, $accion, $detalle = null)
{
    consultar(
        $bd,
        'INSERT INTO registro_actividad (hogar_id, usuario_id, accion, detalle, ip) VALUES (?, ?, ?, ?, ?)',
        'iisss',
        [$hogar_id, $usuario_id, $accion, $detalle === null ? null : mb_substr($detalle, 0, 255), ip_cliente()]
    );
}

// Familiares actuales y lugares reservados por invitaciones pendientes vigentes
function cupos_familia($bd, $hogar_id)
{
    $fila = consultar_fila(
        $bd,
        'SELECT (SELECT COUNT(*) FROM miembros_hogar WHERE hogar_id = ? AND rol = \'familiar\') AS familiares,
                (SELECT COUNT(*) FROM invitaciones_hogar WHERE hogar_id = ? AND estado = \'pendiente\' AND expira_en > NOW()) AS pendientes',
        'ii',
        [$hogar_id, $hogar_id]
    );
    $familiares = (int) $fila['familiares'];
    $pendientes = (int) $fila['pendientes'];
    return [
        'familiares' => $familiares,
        'pendientes' => $pendientes,
        'libres'     => max(0, MAX_FAMILIARES - $familiares - $pendientes),
    ];
}

// Crea una invitación por QR y devuelve el token (no se guarda: solo se puede mostrar ahora)
function crear_invitacion_qr($bd, $hogar_id, $creador_id, $nota)
{
    $token = bin2hex(random_bytes(32));
    consultar(
        $bd,
        'INSERT INTO invitaciones_hogar (hogar_id, token_hash, nota, creada_por, expira_en)
         VALUES (?, ?, NULLIF(?, \'\'), ?, NOW() + INTERVAL ' . (int) DIAS_INVITACION . ' DAY)',
        'issi',
        [$hogar_id, hash('sha256', $token), $nota, $creador_id]
    );
    registrar_actividad($bd, $hogar_id, $creador_id, 'invitacion_creada', 'QR' . ($nota !== '' ? ': ' . $nota : ''));
    return $token;
}

function crear_invitacion_cuenta($bd, $hogar_id, $creador_id, $para_usuario_id, $nombre)
{
    consultar(
        $bd,
        'INSERT INTO invitaciones_hogar (hogar_id, para_usuario_id, creada_por, expira_en)
         VALUES (?, ?, ?, NOW() + INTERVAL ' . (int) DIAS_INVITACION . ' DAY)',
        'iii',
        [$hogar_id, $para_usuario_id, $creador_id]
    );
    registrar_actividad($bd, $hogar_id, $creador_id, 'invitacion_creada', 'Por correo a ' . $nombre);
}

function token_invitacion_valido($token)
{
    return is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1;
}

// Invitación con su hogar y quién la creó. $condicion: 'token' (por hash) o 'id'.
function buscar_invitacion($bd, $condicion, $valor)
{
    $where = $condicion === 'token' ? 'i.token_hash = ?' : 'i.id = ?';
    return consultar_fila(
        $bd,
        'SELECT i.id, i.hogar_id, i.para_usuario_id, i.estado, i.expira_en <= NOW() AS vencida,
                UNIX_TIMESTAMP(i.expira_en) AS expira_ts, h.nombre AS hogar_nombre, h.persona_nombre,
                u.nombre AS creador_nombre
         FROM invitaciones_hogar i
         JOIN hogares h ON h.id = i.hogar_id
         LEFT JOIN usuarios u ON u.id = i.creada_por
         WHERE ' . $where,
        $condicion === 'token' ? 's' : 'i',
        [$condicion === 'token' ? hash('sha256', $valor) : (int) $valor]
    );
}

// Por qué una invitación no se puede usar, o null si se puede
function problema_invitacion($invitacion, $usuario_id = null)
{
    if (!$invitacion) {
        return 'Esta invitación no existe. Pídele a quien te invitó un QR nuevo.';
    }
    if ($invitacion['estado'] === 'aceptada') {
        return 'Esta invitación ya se usó. Cada invitación sirve para una sola persona.';
    }
    if ($invitacion['estado'] === 'revocada') {
        return 'Esta invitación fue anulada por el titular del hogar.';
    }
    if ($invitacion['estado'] === 'rechazada') {
        return 'Esta invitación fue rechazada.';
    }
    if ((int) $invitacion['vencida'] === 1) {
        return 'Esta invitación venció. Pídele a quien te invitó un QR nuevo.';
    }
    if ($usuario_id !== null && $invitacion['para_usuario_id'] !== null && (int) $invitacion['para_usuario_id'] !== (int) $usuario_id) {
        return 'Esta invitación es para otra cuenta.';
    }
    return null;
}

// Suma al usuario como familiar. Devuelve [true, hogar_id] o [false, motivo].
// La transacción bloquea el hogar para que dos aceptaciones simultáneas no pasen el límite.
function aceptar_invitacion($bd, $invitacion_id, $usuario_id, $nombre)
{
    mysqli_begin_transaction($bd);
    try {
        $invitacion = consultar_fila(
            $bd,
            'SELECT i.id, i.hogar_id, i.para_usuario_id, i.estado, i.expira_en <= NOW() AS vencida
             FROM invitaciones_hogar i WHERE i.id = ? FOR UPDATE',
            'i',
            [$invitacion_id]
        );
        $motivo = problema_invitacion($invitacion, $usuario_id);
        if ($motivo === null) {
            $hogar_id = (int) $invitacion['hogar_id'];
            consultar_fila($bd, 'SELECT id FROM hogares WHERE id = ? FOR UPDATE', 'i', [$hogar_id]);
            if (rol_en_hogar($bd, $usuario_id, $hogar_id) !== null) {
                $motivo = 'Ya eres parte de este hogar.';
            } else {
                $familiares = (int) consultar_fila(
                    $bd,
                    'SELECT COUNT(*) AS n FROM miembros_hogar WHERE hogar_id = ? AND rol = \'familiar\'',
                    'i',
                    [$hogar_id]
                )['n'];
                if ($familiares >= MAX_FAMILIARES) {
                    $motivo = 'Este hogar ya tiene el máximo de ' . MAX_FAMILIARES . ' familiares. Pídele al titular que libere un lugar.';
                }
            }
        }
        if ($motivo !== null) {
            mysqli_rollback($bd);
            return [false, $motivo];
        }
        consultar($bd, 'INSERT INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'familiar\')', 'ii', [$hogar_id, $usuario_id]);
        consultar(
            $bd,
            'UPDATE invitaciones_hogar SET estado = \'aceptada\', aceptada_por = ?, respondida_en = NOW() WHERE id = ?',
            'ii',
            [$usuario_id, $invitacion_id]
        );
        registrar_actividad($bd, $hogar_id, $usuario_id, 'invitacion_aceptada', $nombre . ' se sumó como familiar');
        mysqli_commit($bd);
        return [true, $hogar_id];
    } catch (Throwable $error) {
        mysqli_rollback($bd);
        throw $error;
    }
}

function rechazar_invitacion($bd, $invitacion_id, $usuario_id, $nombre)
{
    $cambiadas = consultar(
        $bd,
        'UPDATE invitaciones_hogar SET estado = \'rechazada\', respondida_en = NOW()
         WHERE id = ? AND para_usuario_id = ? AND estado = \'pendiente\'',
        'ii',
        [$invitacion_id, $usuario_id]
    );
    if ($cambiadas === 1) {
        $hogar = consultar_fila($bd, 'SELECT hogar_id FROM invitaciones_hogar WHERE id = ?', 'i', [$invitacion_id]);
        registrar_actividad($bd, (int) $hogar['hogar_id'], $usuario_id, 'invitacion_rechazada', $nombre . ' rechazó la invitación');
    }
    return $cambiadas === 1;
}

function revocar_invitacion($bd, $invitacion_id, $hogar_id, $titular_id)
{
    $cambiadas = consultar(
        $bd,
        'UPDATE invitaciones_hogar SET estado = \'revocada\', revocada_por = ?, revocada_en = NOW()
         WHERE id = ? AND hogar_id = ? AND estado = \'pendiente\'',
        'iii',
        [$titular_id, $invitacion_id, $hogar_id]
    );
    if ($cambiadas === 1) {
        registrar_actividad($bd, $hogar_id, $titular_id, 'invitacion_revocada', 'Invitación #' . $invitacion_id);
    }
    return $cambiadas === 1;
}

// Invitaciones del hogar para la lista del titular (las más recientes primero)
function invitaciones_del_hogar($bd, $hogar_id)
{
    return consultar_todas(
        $bd,
        'SELECT i.id, i.nota, i.estado, i.token_hash IS NOT NULL AS por_qr,
                i.expira_en <= NOW() AS vencida,
                UNIX_TIMESTAMP(i.creada_en) AS creada_ts, UNIX_TIMESTAMP(i.expira_en) AS expira_ts,
                p.nombre AS para_nombre, p.email AS para_email, a.nombre AS aceptada_nombre
         FROM invitaciones_hogar i
         LEFT JOIN usuarios p ON p.id = i.para_usuario_id
         LEFT JOIN usuarios a ON a.id = i.aceptada_por
         WHERE i.hogar_id = ?
         ORDER BY i.id DESC
         LIMIT 20',
        'i',
        [$hogar_id]
    );
}

// Invitaciones por correo que esperan respuesta de esta cuenta
function invitaciones_para_mi($bd, $usuario_id)
{
    return consultar_todas(
        $bd,
        'SELECT i.id, h.nombre AS hogar_nombre, u.nombre AS creador_nombre, UNIX_TIMESTAMP(i.expira_en) AS expira_ts
         FROM invitaciones_hogar i
         JOIN hogares h ON h.id = i.hogar_id
         LEFT JOIN usuarios u ON u.id = i.creada_por
         WHERE i.para_usuario_id = ? AND i.estado = \'pendiente\' AND i.expira_en > NOW()
         ORDER BY i.id DESC',
        'i',
        [$usuario_id]
    );
}

// Estado visible: pendiente, aceptada, vencida, revocada o rechazada
function estado_invitacion($invitacion)
{
    if ($invitacion['estado'] === 'pendiente' && (int) $invitacion['vencida'] === 1) {
        return 'vencida';
    }
    return $invitacion['estado'];
}
