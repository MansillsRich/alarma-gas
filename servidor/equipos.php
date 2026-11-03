<?php
// =====================================================================
//  Estado de los equipos: se usa en el panel y en api.php
// =====================================================================

require_once __DIR__ . '/funciones.php';

// Clave y texto del estado de un equipo a partir de su última lectura
function estado_equipo($lectura, $ahora)
{
    if (!$lectura || $lectura['ts'] === null) {
        return ['sin-datos', 'Sin datos todavía'];
    }
    if ($ahora - (int) $lectura['ts'] > SEGUNDOS_SIN_DATOS) {
        return ['sin-conexion', 'Sin conexión'];
    }
    if ((int) $lectura['alarma'] === 1) {
        return ['peligro', 'Gas detectado'];
    }
    if ((int) $lectura['calentando'] === 1) {
        return ['calentando', 'Calentando sensor'];
    }
    if ($lectura['temperatura'] !== null && (float) $lectura['temperatura'] >= TEMP_ALERTA) {
        return ['calor', 'Temperatura alta'];
    }
    return ['normal', 'Normal'];
}

// Hogares del usuario con sus equipos y la última lectura de cada uno.
// Solo cuenta lecturas desde que el equipo se vinculó a ese hogar.
function hogares_con_equipos($bd, $usuario_id)
{
    $filas = consultar_todas(
        $bd,
        'SELECT h.id AS hogar_id, h.nombre AS hogar_nombre, h.persona_nombre, m.rol,
                d.id AS dispositivo_id, d.serial, d.nombre AS dispositivo_nombre,
                l.gas, l.umbral, l.temperatura, l.humedad, l.alarma, l.calentando,
                UNIX_TIMESTAMP(l.registrado_en) AS ts
         FROM miembros_hogar m
         JOIN hogares h ON h.id = m.hogar_id
         LEFT JOIN dispositivos d ON d.hogar_id = h.id
         LEFT JOIN lecturas l ON l.id = (
             SELECT l2.id FROM lecturas l2
             WHERE l2.dispositivo = d.serial AND l2.registrado_en >= d.vinculado_en
             ORDER BY l2.registrado_en DESC, l2.id DESC
             LIMIT 1
         )
         WHERE m.usuario_id = ?
         ORDER BY h.nombre, h.id, d.nombre, d.id',
        'i',
        [$usuario_id]
    );

    $ahora = (int) mysqli_fetch_row(mysqli_query($bd, 'SELECT UNIX_TIMESTAMP()'))[0];
    $hogares = [];
    foreach ($filas as $fila) {
        $id = (int) $fila['hogar_id'];
        if (!isset($hogares[$id])) {
            $hogares[$id] = [
                'id'             => $id,
                'nombre'         => $fila['hogar_nombre'],
                'persona_nombre' => $fila['persona_nombre'],
                'rol'            => $fila['rol'],
                'equipos'        => [],
            ];
        }
        if ($fila['dispositivo_id'] === null) {
            continue;
        }
        [$estado, $texto] = estado_equipo($fila, $ahora);
        $hogares[$id]['equipos'][] = [
            'id'          => (int) $fila['dispositivo_id'],
            'serial'      => $fila['serial'],
            'nombre'      => $fila['dispositivo_nombre'],
            'estado'      => $estado,
            'estado_texto'=> $texto,
            'gas'         => $fila['gas'] === null ? null : (int) $fila['gas'],
            'umbral'      => $fila['umbral'] === null ? null : (int) $fila['umbral'],
            'temperatura' => $fila['temperatura'] === null ? null : (float) $fila['temperatura'],
            'humedad'     => $fila['humedad'] === null ? null : (float) $fila['humedad'],
            'ts'          => $fila['ts'] === null ? null : (int) $fila['ts'],
        ];
    }
    return ['ahora' => $ahora, 'hogares' => array_values($hogares)];
}
