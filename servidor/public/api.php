<?php
// =====================================================================
//  api.php - Datos en JSON para el panel y el dashboard (requiere sesión)
//
//  GET api.php?panel=1                       -> hogares y estado de cada equipo
//  GET api.php?id=7                          -> estado actual + eventos del equipo 7
//  GET api.php?id=7&serie=1&minutos=60       -> además, la serie histórica y la tabla
//  Solo responde por equipos de hogares a los que pertenece el usuario.
// =====================================================================

require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../equipos.php';

$usuario = usuario_actual();
if ($usuario === null) {
    responder_json(['ok' => false, 'error' => 'Inicia sesión para ver los datos.'], 401);
}
session_write_close();   // la sesión ya no se modifica: libera el bloqueo para otras pestañas

$rangos_permitidos = [15, 60, 360, 1440];   // 15 min, 1 h, 6 h, 24 h
$puntos_maximos = 360;                       // tope de puntos por gráfico

try {
    $bd = conectar_bd();

    // ---------- Panel: todos los hogares del usuario ----------
    if (($_GET['panel'] ?? '') === '1') {
        $datos = hogares_con_equipos($bd, $usuario['id']);
        responder_json(['ok' => true, 'ahora' => $datos['ahora'], 'hogares' => $datos['hogares']]);
    }

    // ---------- Un equipo ----------
    $equipo = dispositivo_del_usuario($bd, $usuario['id'], (int) ($_GET['id'] ?? 0));
    if (!$equipo) {
        responder_json(['ok' => false, 'error' => 'Equipo no encontrado.'], 404);
    }
    $serial = $equipo['serial'];
    $desde = (int) $equipo['vinculado_ts'];   // el hogar solo ve datos desde que vinculó el equipo
    $ahora = (int) mysqli_fetch_row(mysqli_query($bd, 'SELECT UNIX_TIMESTAMP()'))[0];

    $fila = consultar_fila(
        $bd,
        'SELECT gas, umbral, temperatura, humedad, alarma, calentando, uptime_s, rssi,
                UNIX_TIMESTAMP(registrado_en) AS ts
         FROM lecturas
         WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)
         ORDER BY registrado_en DESC, id DESC LIMIT 1',
        'si',
        [$serial, $desde]
    );

    $ultima = null;
    if ($fila) {
        $ultima = [
            'gas'         => (int) $fila['gas'],
            'umbral'      => (int) $fila['umbral'],
            'temperatura' => $fila['temperatura'] === null ? null : (float) $fila['temperatura'],
            'humedad'     => $fila['humedad'] === null ? null : (float) $fila['humedad'],
            'alarma'      => (int) $fila['alarma'] === 1,
            'calentando'  => (int) $fila['calentando'] === 1,
            'uptime_s'    => $fila['uptime_s'] === null ? null : (int) $fila['uptime_s'],
            'rssi'        => $fila['rssi'] === null ? null : (int) $fila['rssi'],
            'ts'          => (int) $fila['ts'],
        ];
    }
    [$estado] = estado_equipo($fila, $ahora);

    $eventos = [];
    foreach (consultar_todas(
        $bd,
        'SELECT tipo, detalle, UNIX_TIMESTAMP(registrado_en) AS ts FROM eventos
         WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)
         ORDER BY id DESC LIMIT 8',
        'si',
        [$serial, $desde]
    ) as $evento) {
        $eventos[] = ['tipo' => $evento['tipo'], 'detalle' => $evento['detalle'], 'ts' => (int) $evento['ts']];
    }

    $respuesta = [
        'ok'          => true,
        'dispositivo' => ['id' => (int) $equipo['id'], 'nombre' => $equipo['nombre'], 'serial' => $serial, 'hogar' => $equipo['hogar_nombre']],
        'ahora'       => $ahora,
        'estado'      => $estado,
        'en_linea'    => $ultima !== null && ($ahora - $ultima['ts']) <= SEGUNDOS_SIN_DATOS,
        'ultima'      => $ultima,
        'eventos'     => $eventos,
    ];

    // ---------- Serie histórica (gráficos) y tabla de lecturas ----------
    if (($_GET['serie'] ?? '') === '1') {
        $minutos = (int) ($_GET['minutos'] ?? 15);
        if (!in_array($minutos, $rangos_permitidos, true)) {
            $minutos = 15;
        }
        // Agrupa en tramos para no enviar miles de puntos: 15 min -> 3 s, 24 h -> 240 s
        $tramo = max(2, (int) ceil($minutos * 60 / $puntos_maximos));
        $inicio = max($desde, $ahora - $minutos * 60);

        // El gas usa el MÁXIMO del tramo para no esconder un pico; temperatura y humedad, el promedio.
        $serie = [];
        foreach (consultar_todas(
            $bd,
            'SELECT FLOOR(UNIX_TIMESTAMP(registrado_en) / ?) * ? AS t,
                    MAX(gas) AS gas, ROUND(AVG(temperatura), 1) AS temperatura, ROUND(AVG(humedad), 1) AS humedad
             FROM lecturas
             WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)
             GROUP BY t ORDER BY t',
            'iisi',
            [$tramo, $tramo, $serial, $inicio]
        ) as $punto) {
            $serie[] = [
                'ts'          => (int) $punto['t'],
                'gas'         => (int) $punto['gas'],
                'temperatura' => $punto['temperatura'] === null ? null : (float) $punto['temperatura'],
                'humedad'     => $punto['humedad'] === null ? null : (float) $punto['humedad'],
            ];
        }

        $tabla = [];
        foreach (consultar_todas(
            $bd,
            'SELECT gas, temperatura, humedad, alarma, UNIX_TIMESTAMP(registrado_en) AS ts
             FROM lecturas WHERE dispositivo = ? AND registrado_en >= FROM_UNIXTIME(?)
             ORDER BY registrado_en DESC, id DESC LIMIT 20',
            'si',
            [$serial, $desde]
        ) as $lectura) {
            $tabla[] = [
                'ts'          => (int) $lectura['ts'],
                'gas'         => (int) $lectura['gas'],
                'temperatura' => $lectura['temperatura'] === null ? null : (float) $lectura['temperatura'],
                'humedad'     => $lectura['humedad'] === null ? null : (float) $lectura['humedad'],
                'alarma'      => (int) $lectura['alarma'] === 1,
            ];
        }

        $respuesta['minutos'] = $minutos;
        $respuesta['tramo_s'] = $tramo;
        $respuesta['serie'] = $serie;
        $respuesta['tabla'] = $tabla;
    }

    responder_json($respuesta);
} catch (mysqli_sql_exception $error) {
    registrar_error('api', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo leer la base de datos.'], 500);
}
