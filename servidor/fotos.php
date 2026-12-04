<?php
// =====================================================================
//  fotos.php - Fotos de perfil de familiares y personas cuidadas (P16)
//
//  - Se valida el contenido real (no la extensión) y el tamaño.
//  - La imagen se vuelve a dibujar con GD en 400x400 JPEG: así se pierden
//    todos los metadatos (EXIF con la ubicación GPS de la casa, modelo, etc.).
//  - Se guarda en DIR_FOTOS, fuera de public/, con un nombre aleatorio.
//  - Solo se entrega por public/foto.php, que comprueba que quien la pide
//    pertenece al mismo hogar. No hay enlaces públicos.
// =====================================================================

require_once __DIR__ . '/familia.php';

const FOTO_LADO = 400;                    // px del cuadrado guardado
const FOTO_MAX_PIXELES = 40000000;        // 40 MP: evita "bombas" de descompresión

// GD instalado y carpeta con permiso de escritura
function fotos_disponibles()
{
    return function_exists('imagecreatefromstring') && function_exists('imagejpeg')
        && is_dir(DIR_FOTOS) && is_writable(DIR_FOTOS);
}

function nombre_foto_valido($nombre)
{
    return is_string($nombre) && preg_match('/^[0-9a-f]{32}\.jpg$/', $nombre) === 1;
}

function ruta_foto($nombre)
{
    return nombre_foto_valido($nombre) ? rtrim(DIR_FOTOS, '/') . '/' . $nombre : null;
}

// Procesa $_FILES[$campo]. Devuelve [nombre_archivo, null] o [null, mensaje de error].
function guardar_foto_subida($campo)
{
    if (!fotos_disponibles()) {
        return [null, 'Las fotos todavía no están habilitadas en este servidor.'];
    }
    $archivo = $_FILES[$campo] ?? null;
    $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
        || ($error === UPLOAD_ERR_OK && $archivo['size'] > FOTO_MAX_MB * 1048576)) {
        return [null, 'La foto pesa demasiado. El máximo es ' . FOTO_MAX_MB . ' MB.'];
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        return [null, 'Elige una foto.'];
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
        return [null, 'No se pudo recibir la foto. Inténtalo de nuevo.'];
    }

    // Tipo real según su contenido
    $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
    $soportados = ['image/jpeg' => IMG_JPG, 'image/png' => IMG_PNG, 'image/webp' => IMG_WEBP];
    if (!isset($soportados[$tipo]) || !(imagetypes() & $soportados[$tipo])) {
        return [null, 'El archivo no es una foto válida. Usa JPG, PNG o WebP.'];
    }
    $medidas = @getimagesize($archivo['tmp_name']);
    if (!$medidas || $medidas[0] < 1 || $medidas[1] < 1 || $medidas[0] * $medidas[1] > FOTO_MAX_PIXELES) {
        return [null, 'La foto es demasiado grande o está dañada.'];
    }

    $origen = @imagecreatefromstring((string) file_get_contents($archivo['tmp_name']));
    if (!$origen) {
        return [null, 'La foto está dañada. Prueba con otra.'];
    }
    $origen = enderezar_foto($origen, $archivo['tmp_name'], $tipo);

    // Recorte cuadrado al centro y reducción a FOTO_LADO
    $ancho = imagesx($origen);
    $alto = imagesy($origen);
    $lado = min($ancho, $alto);
    $destino = imagecreatetruecolor(FOTO_LADO, FOTO_LADO);
    imagefill($destino, 0, 0, imagecolorallocate($destino, 255, 255, 255));   // fondo para PNG transparentes
    imagecopyresampled($destino, $origen, 0, 0, (int) (($ancho - $lado) / 2), (int) (($alto - $lado) / 2), FOTO_LADO, FOTO_LADO, $lado, $lado);

    $nombre = bin2hex(random_bytes(16)) . '.jpg';
    $ruta = ruta_foto($nombre);
    $temporal = $ruta . '.tmp';
    $ok = imagejpeg($destino, $temporal, 82) && rename($temporal, $ruta);
    if (!$ok) {
        @unlink($temporal);
        return [null, 'No se pudo guardar la foto. Avisa al administrador.'];
    }
    @chmod($ruta, 0640);
    return [$nombre, null];
}

// Gira según la orientación EXIF de los celulares (la foto final no conserva el EXIF)
function enderezar_foto($imagen, $ruta, $tipo)
{
    if ($tipo !== 'image/jpeg' || !function_exists('exif_read_data')) {
        return $imagen;
    }
    $exif = @exif_read_data($ruta);
    $grados = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
    return $grados ? imagerotate($imagen, $grados, 0) : $imagen;
}

function borrar_foto($nombre)
{
    $ruta = ruta_foto($nombre);
    if ($ruta !== null && is_file($ruta)) {
        @unlink($ruta);
    }
}

// URL de la foto (la versión cambia cuando cambia el archivo, para no ver una vieja en caché)
function url_foto($tipo, $id, $nombre)
{
    if (!nombre_foto_valido($nombre)) {
        return null;
    }
    return 'foto.php?' . $tipo . '=' . (int) $id . '&amp;v=' . substr($nombre, 0, 8);
}

// Avatar: la foto si hay, o las iniciales
function avatar_html($nombre, $url, $clase = '')
{
    $clase = trim('avatar ' . $clase);
    if ($url) {
        return '<span class="' . $clase . '"><img src="' . $url . '" alt="" loading="lazy" width="84" height="84"></span>';
    }
    return '<span class="' . $clase . '" aria-hidden="true">' . e(iniciales($nombre)) . '</span>';
}
