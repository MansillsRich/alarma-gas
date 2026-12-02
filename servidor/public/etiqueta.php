<?php
// =====================================================================
//  etiqueta.php - Etiqueta imprimible con el QR de activación (solo admin)
//  Va dentro de la caja del detector. El QR abre vincular.php con el
//  código ya escrito, así el cliente no tiene que tipearlo.
//    etiqueta.php?id=7      una etiqueta
//    etiqueta.php?libres=1  todas las de equipos sin vincular
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_admin();

try {
    $bd = conectar_bd();
    if (!empty($_GET['libres'])) {
        $equipos = consultar_todas($bd, 'SELECT id, serial, codigo_vinculacion FROM dispositivos WHERE hogar_id IS NULL ORDER BY id');
    } else {
        $equipos = consultar_todas($bd, 'SELECT id, serial, codigo_vinculacion FROM dispositivos WHERE id = ?', 'i', [(int) ($_GET['id'] ?? 0)]);
    }
} catch (mysqli_sql_exception $error) {
    registrar_error('etiqueta', $error);
    http_response_code(500);
    exit('No se pudo cargar la etiqueta. Inténtalo en unos minutos.');
}

$pagina_vincular = url_base(true) . '/vincular.php';

encabezado('Etiquetas QR', $usuario, 'admin', 'pagina-etiqueta');
?>
<header class="pagina-cabecera no-imprimir">
    <p class="migas"><a href="admin.php">Equipos</a></p>
    <h1>Etiquetas de activación</h1>
    <p class="subtitulo">Imprímelas y pon una dentro de la caja de cada detector. Al escanear el QR se abre la página para agregar el equipo con el código ya escrito.</p>
    <div class="acciones">
        <button type="button" class="boton boton-principal" id="imprimir">Imprimir</button>
        <a class="boton" href="etiqueta.php?libres=1">Todas las de equipos sin vincular</a>
    </div>
    <?php if (url_base() === ''): ?>
    <p class="aviso aviso-error">Estás viendo esta página desde la misma instancia (127.0.0.1): el QR no funcionaría en otro celular. Ábrela con la IP pública o el dominio del sitio.</p>
    <?php elseif (URL_PUBLICA === ''): ?>
    <p class="ayuda">El QR apunta a <code><?= e($pagina_vincular) ?></code>. Si después configuras un dominio con https.sh, imprime las nuevas etiquetas desde el dominio.</p>
    <?php endif; ?>
</header>

<?php if (!$equipos): ?>
<p class="tenue">No hay equipos para imprimir.</p>
<?php endif; ?>

<div class="etiquetas">
<?php foreach ($equipos as $equipo):
    $codigo = formato_codigo($equipo['codigo_vinculacion']);
    $enlace = $pagina_vincular . '?codigo=' . $codigo;
?>
    <article class="etiqueta">
        <div class="etiqueta-marca">
            <img class="etiqueta-logo" src="img/icono-claro.png" alt="" width="26" height="26">
            <span><strong>Gas</strong><span class="etiqueta-safe">Safe</span></span>
        </div>
        <div class="etiqueta-cuerpo">
            <div class="qr" data-qr="<?= e($enlace) ?>" data-qr-titulo="Código QR de activación"></div>
            <div class="etiqueta-texto">
                <p class="etiqueta-titulo">Activa tu detector</p>
                <ol>
                    <li>Escanea el código con la cámara del celular.</li>
                    <li>Entra o crea tu cuenta.</li>
                    <li>Elige el hogar y listo.</li>
                </ol>
            </div>
        </div>
        <div class="etiqueta-pie">
            <p>Sin cámara: entra a <strong><?= e(preg_replace('#^https?://#', '', $pagina_vincular)) ?></strong> y escribe el código</p>
            <p class="etiqueta-codigo"><?= e($codigo) ?></p>
            <p class="etiqueta-serie">Equipo <?= e($equipo['serial']) ?></p>
        </div>
    </article>
<?php endforeach; ?>
</div>
<?php
pie(['vendor/qrcode.js', 'js/qr.js', 'js/etiqueta.js']);
