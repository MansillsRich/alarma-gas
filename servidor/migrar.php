<?php
// =====================================================================
//  migrar.php - Crea o actualiza las tablas a partir de base_datos.sql
//  Uso (en la instancia o en tu Mac):  php servidor/migrar.php
//  instalar.sh y actualizar.sh lo ejecutan solos.
// =====================================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/funciones.php';

$sql = file_get_contents(__DIR__ . '/base_datos.sql');

try {
    $bd = conectar_bd();
    mysqli_multi_query($bd, $sql);
    do {
        $resultado = mysqli_store_result($bd);
        if ($resultado) {
            mysqli_free_result($resultado);
        }
    } while (mysqli_more_results($bd) && mysqli_next_result($bd));
    mysqli_close($bd);
    echo "Base de datos al día.\n";
} catch (mysqli_sql_exception $error) {
    fwrite(STDERR, 'Error al migrar la base de datos: ' . $error->getMessage() . "\n");
    exit(1);
}
