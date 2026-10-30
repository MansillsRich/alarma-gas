<?php
// =====================================================================
//  Funciones compartidas: conexión a la base de datos, respuestas JSON
//  y validación de los datos que llegan desde la ESP32.
//  Este archivo está fuera de public/, así que no es accesible por web.
// =====================================================================

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit('Falta servidor/config.php. Ejecuta instalar.sh o copia config.ejemplo.php como config.php.');
}
require_once __DIR__ . '/config.php';

function conectar_bd()
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conexion = mysqli_connect(DB_HOST, DB_USUARIO, DB_CLAVE, DB_NOMBRE);
    mysqli_set_charset($conexion, 'utf8mb4');
    return $conexion;
}

function responder_json($datos, $codigo = 200)
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function registrar_error($contexto, $error)
{
    error_log('[alarma-gas] ' . $contexto . ': ' . $error->getMessage());
}

function dispositivo_valido($id)
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,50}$/', $id) === 1;
}

// Devuelve un entero dentro del rango o null si el valor no sirve.
function leer_entero($valor, $minimo, $maximo)
{
    if (is_bool($valor)) {
        return $valor ? 1 : 0;
    }
    if (!is_numeric($valor)) {
        return null;
    }
    $numero = (int) round((float) $valor);
    if ($numero < $minimo || $numero > $maximo) {
        return null;
    }
    return $numero;
}

// Devuelve un decimal con 1 cifra dentro del rango, o null (dato ausente o fuera de rango).
function leer_decimal($valor, $minimo, $maximo)
{
    if (!is_numeric($valor)) {
        return null;
    }
    $numero = round((float) $valor, 1);
    if ($numero < $minimo || $numero > $maximo) {
        return null;
    }
    return $numero;
}

// Acepta "cerrada"/"abierta", 1/0 o true/false. Devuelve 1 (cerrada), 0 (abierta) o null.
function leer_valvula($valor)
{
    if ($valor === 'cerrada') {
        return 1;
    }
    if ($valor === 'abierta') {
        return 0;
    }
    return leer_entero($valor, 0, 1);
}
