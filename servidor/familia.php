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
    // Límite único (MAX_MIEMBROS_HOGAR): personas del hogar, titular incluido,
    // más invitaciones pendientes, que reservan un lugar. Las solicitudes por el
    // QR del detector no reservan: cualquiera con el código de la caja podría llenar el hogar.
    $fila = consultar_fila(
        $bd,
        'SELECT (SELECT COUNT(*) FROM miembros_hogar WHERE hogar_id = ?) AS miembros,
                (SELECT COUNT(*) FROM invitaciones_hogar WHERE hogar_id = ? AND estado = \'pendiente\' AND expira_en > NOW()) AS pendientes',
        'ii',
        [$hogar_id, $hogar_id]
    );
    $miembros = (int) $fila['miembros'];
    $pendientes = (int) $fila['pendientes'];
    return [
        'miembros'   => $miembros,
        'pendientes' => $pendientes,
        'libres'     => max(0, MAX_MIEMBROS_HOGAR - $miembros - $pendientes),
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
                // La invitación ya reservaba su lugar: basta con que haya espacio entre los miembros
                $miembros = (int) consultar_fila($bd, 'SELECT COUNT(*) AS n FROM miembros_hogar WHERE hogar_id = ?', 'i', [$hogar_id])['n'];
                if ($miembros >= MAX_MIEMBROS_HOGAR) {
                    $motivo = 'Este hogar ya tiene el máximo de ' . MAX_MIEMBROS_HOGAR . ' personas. Pídele al titular que libere un lugar.';
                }
            }
        }
        if ($motivo !== null) {
            mysqli_rollback($bd);
            return [false, $motivo];
        }
        consultar($bd, 'INSERT INTO miembros_hogar (hogar_id, usuario_id, rol) VALUES (?, ?, \'familiar\')', 'ii', [$hogar_id, $usuario_id]);
        // Si también había pedido unirse por el QR del detector, esa solicitud ya no hace falta
        consultar($bd, 'DELETE FROM solicitudes_hogar WHERE hogar_id = ? AND usuario_id = ?', 'ii', [$hogar_id, $usuario_id]);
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

// ---------------------------------------------------------------------
//  Persona cuidada (sin cuenta propia: un perfil por hogar)
// ---------------------------------------------------------------------

// Datos básicos (en hogares) + ficha (en personas_cuidadas, puede no existir todavía).
// Nunca se usa en hogares_con_equipos() ni en la API de n8n: lleva información médica.
function ficha_persona($bd, $hogar_id)
{
    return consultar_fila(
        $bd,
        'SELECT h.id AS hogar_id, h.nombre AS hogar_nombre, h.direccion, h.notas, h.persona_nombre, h.persona_telefono,
                p.correo, p.foto, p.movilidad, p.info_emergencia, p.notas_emergencia, p.alergias, p.medicamentos,
                COALESCE(p.salud_visible, 1) AS salud_visible,
                UNIX_TIMESTAMP(p.actualizado_en) AS actualizado_ts, u.nombre AS actualizado_nombre
         FROM hogares h
         LEFT JOIN personas_cuidadas p ON p.hogar_id = h.id
         LEFT JOIN usuarios u ON u.id = p.actualizado_por
         WHERE h.id = ?',
        'i',
        [$hogar_id]
    );
}

// Alergias y medicamentos: el titular siempre; los familiares si el titular lo permite
function puede_ver_salud($rol, $ficha)
{
    return $rol === 'titular' || (int) $ficha['salud_visible'] === 1;
}

// "Rosa Muñoz" -> "RM" (avatar mientras no haya foto)
function iniciales($nombre)
{
    $partes = preg_split('/\s+/u', trim((string) $nombre), -1, PREG_SPLIT_NO_EMPTY);
    if (!$partes) {
        return '?';
    }
    $letras = mb_substr($partes[0], 0, 1) . (count($partes) > 1 ? mb_substr(end($partes), 0, 1) : '');
    return mb_strtoupper($letras);
}

// ---------------------------------------------------------------------
//  Bitácora familiar y permisos
// ---------------------------------------------------------------------

const TIPOS_NOVEDAD = ['visita' => 'Visita', 'observacion' => 'Observación', 'novedad' => 'Novedad'];

function novedades_del_hogar($bd, $hogar_id, $limite = 30)
{
    return consultar_todas(
        $bd,
        'SELECT n.id, n.usuario_id, n.tipo, n.texto, UNIX_TIMESTAMP(n.ocurrido_en) AS ocurrido_ts, u.nombre AS autor
         FROM novedades_hogar n LEFT JOIN usuarios u ON u.id = n.usuario_id
         WHERE n.hogar_id = ? ORDER BY n.ocurrido_en DESC, n.id DESC LIMIT ' . (int) $limite,
        'i',
        [$hogar_id]
    );
}

// Últimos cambios importantes del hogar (solo para el titular)
function actividad_del_hogar($bd, $hogar_id, $limite = 15)
{
    return consultar_todas(
        $bd,
        'SELECT a.accion, a.detalle, UNIX_TIMESTAMP(a.creado_en) AS ts, u.nombre AS autor
         FROM registro_actividad a LEFT JOIN usuarios u ON u.id = a.usuario_id
         WHERE a.hogar_id = ? ORDER BY a.id DESC LIMIT ' . (int) $limite,
        'i',
        [$hogar_id]
    );
}

// Texto legible de cada acción del registro
function texto_accion($accion)
{
    return [
        'invitacion_creada'    => 'Creó una invitación',
        'invitacion_aceptada'  => 'Aceptó una invitación',
        'invitacion_rechazada' => 'Rechazó una invitación',
        'invitacion_revocada'  => 'Anuló una invitación',
        'solicitud_aprobada'  => 'Aprobó una solicitud para unirse',
        'solicitud_rechazada' => 'Rechazó una solicitud para unirse',
        'familiar_quitado'     => 'Quitó a un familiar',
        'familiar_salio'       => 'Salió del hogar',
        'hogar_editado'        => 'Editó los datos del hogar',
        'ficha_editada'        => 'Editó el perfil de la persona cuidada',
        'novedad_registrada'   => 'Registró en la bitácora',
        'novedad_borrada'      => 'Borró una entrada de la bitácora',
        'equipo_renombrado'    => 'Cambió el nombre de un equipo',
        'equipo_desvinculado'  => 'Desvinculó un equipo',
        'foto_cambiada'        => 'Cambió una foto',
        'hogar_eliminado'      => 'Eliminó el hogar',
    ][$accion] ?? $accion;
}
