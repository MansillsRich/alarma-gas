<?php
// =====================================================================
//  Plantilla común: <head>, barra de navegación, avisos y pie de página.
//  Uso:  encabezado('Título', $usuario, 'panel');  ...contenido...  pie();
// =====================================================================

require_once __DIR__ . '/sesion.php';

function encabezado($titulo, $usuario = null, $activo = '', $clase_body = '')
{
    cabeceras_seguridad();
    $sitio = e(NOMBRE_SITIO);
    ?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?> - <?= $sitio ?></title>
    <meta name="color-scheme" content="light dark">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M5 24a11 11 0 1 1 22 0' fill='none' stroke='%232a78d6' stroke-width='4' stroke-linecap='round'/%3E%3Cpath d='M16 24 22 13' stroke='%231d2a33' stroke-width='3' stroke-linecap='round'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="css/estilos.css">
</head>
<body class="<?= e($clase_body) ?>">
<?php iconos(); ?>
<nav class="barra">
    <div class="barra-interior">
        <a class="marca" href="<?= $usuario ? 'panel.php' : 'login.php' ?>">
            <svg class="marca-icono" viewBox="0 0 32 32" aria-hidden="true"><path d="M5 24a11 11 0 1 1 22 0"/><path d="M16 24 22 13"/></svg>
            <?= $sitio ?>
        </a>
        <?php if ($usuario): ?>
        <ul class="menu">
            <li><a href="panel.php"<?= $activo === 'panel' ? ' aria-current="page"' : '' ?>>Mis hogares</a></li>
            <li><a href="perfil.php"<?= $activo === 'perfil' ? ' aria-current="page"' : '' ?>>Perfil</a></li>
            <?php if (!empty($usuario['es_admin'])): ?>
            <li><a href="admin.php"<?= $activo === 'admin' ? ' aria-current="page"' : '' ?>>Equipos</a></li>
            <?php endif; ?>
            <li>
                <form method="post" action="salir.php" class="form-salir">
                    <?= campo_csrf() ?>
                    <button type="submit" class="enlace-boton">Salir</button>
                </form>
            </li>
        </ul>
        <?php endif; ?>
    </div>
</nav>
<main class="contenido">
<?php
    foreach (tomar_avisos() as $aviso) {
        echo '<p class="aviso aviso-' . e($aviso['tipo']) . '" role="status">' . e($aviso['texto']) . '</p>';
    }
}

function pie($scripts = [])
{
    ?>
</main>
<footer class="pie">
    <p>Proyecto de Programación Robótica (TINF1121V), Universidad Católica de Temuco.</p>
</footer>
<?php foreach ($scripts as $script): ?>
<script src="<?= e($script) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

// Mensaje de error dentro de un formulario
function errores_formulario($errores)
{
    if (!$errores) {
        return;
    }
    echo '<div class="aviso aviso-error" role="alert"><ul>';
    foreach ($errores as $error) {
        echo '<li>' . e($error) . '</li>';
    }
    echo '</ul></div>';
}

// Íconos SVG que se reutilizan con <use href="#i-...">
function iconos()
{
    ?>
<svg width="0" height="0" class="oculto" aria-hidden="true">
    <symbol id="i-ok" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16.5 9.5"/></symbol>
    <symbol id="i-peligro" viewBox="0 0 24 24"><path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5"/><path d="M12 17.2v.3"/></symbol>
    <symbol id="i-reloj" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
    <symbol id="i-calor" viewBox="0 0 24 24"><path d="M10 14.5V5a2 2 0 1 1 4 0v9.5a4 4 0 1 1-4 0z"/><path d="M12 9v7"/></symbol>
    <symbol id="i-sin-senal" viewBox="0 0 24 24"><path d="M3 3l18 18"/><path d="M8.5 16.5a5 5 0 0 1 7 0"/><path d="M5 12.5a10 10 0 0 1 4-2.3"/><path d="M19 12.5a10 10 0 0 0-3.2-2"/><path d="M12 20h.01"/></symbol>
    <symbol id="i-reinicio" viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 2.4-5.7"/><path d="M4 4v4.5h4.5"/></symbol>
    <symbol id="i-ayuda" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 1 1 3.4 2.4c-.6.3-1 .8-1 1.5v.6"/><path d="M12 17v.3"/></symbol>
    <symbol id="i-cerrar" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></symbol>
    <symbol id="i-telefono"viewBox="0 0 24 24"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></symbol>
</svg>
<?php
}
