<?php
// =====================================================================
//  crear_admin.php - Da permisos de administrador a una cuenta
//  (o crea la cuenta si no existe). Se ejecuta en la instancia:
//
//      php servidor/crear_admin.php tu@correo.cl
//
//  Si la cuenta no existe, pide nombre y contraseña.
// =====================================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/funciones.php';

$email = mb_strtolower(trim($argv[1] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Uso: php servidor/crear_admin.php tu@correo.cl\n");
    exit(1);
}

function preguntar($texto, $oculto = false)
{
    echo $texto;
    if ($oculto) {
        system('stty -echo');
    }
    $respuesta = trim((string) fgets(STDIN));
    if ($oculto) {
        system('stty echo');
        echo "\n";
    }
    return $respuesta;
}

try {
    $bd = conectar_bd();
    $fila = consultar_fila($bd, 'SELECT id, nombre FROM usuarios WHERE email = ?', 's', [$email]);

    if ($fila) {
        consultar($bd, 'UPDATE usuarios SET es_admin = 1 WHERE id = ?', 'i', [$fila['id']]);
        echo "Listo: {$fila['nombre']} ({$email}) ahora es administrador. Cierra sesión y vuelve a entrar para ver el menú Equipos.\n";
        exit(0);
    }

    echo "No existe una cuenta con {$email}; la vamos a crear.\n";
    $nombre = preguntar('Nombre: ');
    $clave = preguntar('Contraseña (mínimo 8 caracteres): ', true);
    if (mb_strlen($nombre) < 2 || strlen($clave) < 8) {
        fwrite(STDERR, "Nombre o contraseña demasiado cortos. No se creó la cuenta.\n");
        exit(1);
    }
    consultar(
        $bd,
        'INSERT INTO usuarios (email, clave_hash, nombre, es_admin) VALUES (?, ?, ?, 1)',
        'sss',
        [$email, password_hash($clave, PASSWORD_DEFAULT), $nombre]
    );
    echo "Listo: se creó la cuenta de administrador {$email}.\n";
} catch (mysqli_sql_exception $error) {
    fwrite(STDERR, 'Error con la base de datos: ' . $error->getMessage() . "\n");
    exit(1);
}
