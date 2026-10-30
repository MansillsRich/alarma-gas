<?php
// =====================================================================
//  api.php - Datos para el dashboard (JSON)
//
//  GET api.php                         -> estado actual + eventos
//  GET api.php?serie=1&minutos=60      -> además, la serie histórica y la tabla
//  Parámetro opcional: dispositivo=esp32-01 (por defecto, el último que envió datos)
// =====================================================================

require_once __DIR__ . '/../funciones.php';

$rangos_permitidos = [15, 60, 360, 1440];   // 15 min, 1 h, 6 h, 24 h
$puntos_maximos = 360;                       // tope de puntos por gráfico

try {
    $bd = conectar_bd();

    // ---- Qué equipo mostrar ----
    $dispositivo = $_GET['dispositivo'] ?? '';
    if ($dispositivo === '') {
        $resultado = mysqli_query($bd, 'SELECT dispositivo FROM lecturas ORDER BY id DESC LIMIT 1');
        $fila = mysqli_fetch_assoc($resultado);
        $dispositivo = $fila ? $fila['dispositivo'] : DISPOSITIVO_POR_DEFECTO;
    }
    if (!dispositivo_valido($dispositivo)) {
        responder_json(['ok' => false, 'error' => 'Nombre de equipo no válido.'], 400);
    }

    $ahora = (int) mysqli_fetch_row(mysqli_query($bd, 'SELECT UNIX_TIMESTAMP()'))[0];

    // ---- Última lectura ----
    $consulta = mysqli_prepare(
        $bd,
        'SELECT gas, umbral, temperatura, humedad, valvula_cerrada, alarma, calentando, uptime_s,
                UNIX_TIMESTAMP(registrado_en) AS ts
         FROM lecturas WHERE dispositivo = ? ORDER BY id DESC LIMIT 1'
    );
    mysqli_stmt_bind_param($consulta, 's', $dispositivo);
    mysqli_stmt_execute($consulta);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($consulta));
    mysqli_stmt_close($consulta);

    $ultima = null;
    if ($fila) {
        $ultima = [
            'gas'             => (int) $fila['gas'],
            'umbral'          => (int) $fila['umbral'],
            'temperatura'     => $fila['temperatura'] === null ? null : (float) $fila['temperatura'],
            'humedad'         => $fila['humedad'] === null ? null : (float) $fila['humedad'],
            'valvula_cerrada' => (int) $fila['valvula_cerrada'] === 1,
            'alarma'          => (int) $fila['alarma'] === 1,
            'calentando'      => (int) $fila['calentando'] === 1,
            'uptime_s'        => $fila['uptime_s'] === null ? null : (int) $fila['uptime_s'],
            'ts'              => (int) $fila['ts'],
        ];
    }

    // ---- Eventos recientes ----
    $consulta = mysqli_prepare(
        $bd,
        'SELECT tipo, detalle, UNIX_TIMESTAMP(registrado_en) AS ts
         FROM eventos WHERE dispositivo = ? ORDER BY id DESC LIMIT 8'
    );
    mysqli_stmt_bind_param($consulta, 's', $dispositivo);
    mysqli_stmt_execute($consulta);
    $resultado = mysqli_stmt_get_result($consulta);
    $eventos = [];
    while ($fila = mysqli_fetch_assoc($resultado)) {
        $eventos[] = ['tipo' => $fila['tipo'], 'detalle' => $fila['detalle'], 'ts' => (int) $fila['ts']];
    }
    mysqli_stmt_close($consulta);

    $respuesta = [
        'ok'          => true,
        'dispositivo' => $dispositivo,
        'ahora'       => $ahora,
        'en_linea'    => $ultima !== null && ($ahora - $ultima['ts']) <= SEGUNDOS_SIN_DATOS,
        'ultima'      => $ultima,
        'eventos'     => $eventos,
    ];

    // ---- Serie histórica (para los gráficos) y tabla de lecturas ----
    if (($_GET['serie'] ?? '') === '1') {
        $minutos = (int) ($_GET['minutos'] ?? 15);
        if (!in_array($minutos, $rangos_permitidos, true)) {
            $minutos = 15;
        }
        // Agrupa en tramos para no enviar miles de puntos: 15 min -> 2 s, 24 h -> 240 s
        $tramo = max(2, (int) ceil($minutos * 60 / $puntos_maximos));

        // El gas usa el MÁXIMO del tramo para no esconder un pico; temperatura y humedad, el promedio.
        $sql = 'SELECT FLOOR(UNIX_TIMESTAMP(registrado_en) / ' . $tramo . ') * ' . $tramo . ' AS t,
                       MAX(gas) AS gas, ROUND(AVG(temperatura), 1) AS temperatura, ROUND(AVG(humedad), 1) AS humedad
                FROM lecturas
                WHERE dispositivo = ? AND registrado_en >= NOW() - INTERVAL ' . $minutos . ' MINUTE
                GROUP BY t ORDER BY t';
        $consulta = mysqli_prepare($bd, $sql);
        mysqli_stmt_bind_param($consulta, 's', $dispositivo);
        mysqli_stmt_execute($consulta);
        $resultado = mysqli_stmt_get_result($consulta);
        $serie = [];
        while ($fila = mysqli_fetch_assoc($resultado)) {
            $serie[] = [
                'ts'          => (int) $fila['t'],
                'gas'         => (int) $fila['gas'],
                'temperatura' => $fila['temperatura'] === null ? null : (float) $fila['temperatura'],
                'humedad'     => $fila['humedad'] === null ? null : (float) $fila['humedad'],
            ];
        }
        mysqli_stmt_close($consulta);

        $consulta = mysqli_prepare(
            $bd,
            'SELECT gas, temperatura, humedad, valvula_cerrada, alarma, UNIX_TIMESTAMP(registrado_en) AS ts
             FROM lecturas WHERE dispositivo = ? ORDER BY id DESC LIMIT 20'
        );
        mysqli_stmt_bind_param($consulta, 's', $dispositivo);
        mysqli_stmt_execute($consulta);
        $resultado = mysqli_stmt_get_result($consulta);
        $tabla = [];
        while ($fila = mysqli_fetch_assoc($resultado)) {
            $tabla[] = [
                'ts'              => (int) $fila['ts'],
                'gas'             => (int) $fila['gas'],
                'temperatura'     => $fila['temperatura'] === null ? null : (float) $fila['temperatura'],
                'humedad'         => $fila['humedad'] === null ? null : (float) $fila['humedad'],
                'valvula_cerrada' => (int) $fila['valvula_cerrada'] === 1,
                'alarma'          => (int) $fila['alarma'] === 1,
            ];
        }
        mysqli_stmt_close($consulta);

        $respuesta['minutos'] = $minutos;
        $respuesta['tramo_s'] = $tramo;
        $respuesta['serie'] = $serie;
        $respuesta['tabla'] = $tabla;
    }

    mysqli_close($bd);
    responder_json($respuesta);
} catch (mysqli_sql_exception $error) {
    registrar_error('api', $error);
    responder_json(['ok' => false, 'error' => 'No se pudo leer la base de datos.'], 500);
}
