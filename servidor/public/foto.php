<?php
// =====================================================================
//  foto.php - Entrega una foto de perfil solo a quien puede verla (P16)
//    foto.php?u=7      foto de la cuenta 7: ella misma o alguien de un hogar en común
//    foto.php?hogar=3  foto de la persona cuidada del hogar 3: solo sus miembros
//  El nombre del archivo sale de la base de datos, nunca de la URL.
// =====================================================================
require_once __DIR__ . '/../sesion.php';
require_once __DIR__ . '/../fotos.php';

function sin_foto()
{
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}

$usuario = usuario_actual();
if ($usuario === null) {
    sin_foto();
}

try {
    $bd = conectar_bd();
    $nombre = null;
    if (isset($_GET['hogar'])) {
        $hogar_id = (int) $_GET['hogar'];
        if (rol_en_hogar($bd, $usuario['id'], $hogar_id) !== null) {
            $nombre = consultar_fila($bd, 'SELECT foto FROM personas_cuidadas WHERE hogar_id = ?', 'i', [$hogar_id])['foto'] ?? null;
        }
    } elseif (isset($_GET['u'])) {
        $otro = (int) $_GET['u'];
        $permitido = $otro === $usuario['id'] || consultar_fila(
            $bd,
            'SELECT 1 FROM miembros_hogar a JOIN miembros_hogar b ON b.hogar_id = a.hogar_id
             WHERE a.usuario_id = ? AND b.usuario_id = ? LIMIT 1',
            'ii',
            [$usuario['id'], $otro]
        );
        if ($permitido) {
            $nombre = consultar_fila($bd, 'SELECT foto FROM usuarios WHERE id = ?', 'i', [$otro])['foto'] ?? null;
        }
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('foto', $error);
    sin_foto();
}

$ruta = ruta_foto($nombre);
if ($ruta === null || !is_file($ruta)) {
    sin_foto();
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($ruta));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'');
header('Cache-Control: private, max-age=300');        // solo el navegador de quien la pidió, por poco tiempo
header('Content-Disposition: inline; filename="foto.jpg"');
readfile($ruta);
