<?php
// =====================================================================
//  panel.php - "Mis hogares": cada hogar con el estado de sus equipos.
//  js/panel.js actualiza los estados cada 5 s sin recargar la página.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../equipos.php';

$usuario = exigir_sesion();

try {
    $bd = conectar_bd();
    $datos = hogares_con_equipos($bd, $usuario['id']);
} catch (mysqli_sql_exception $error) {
    registrar_error('panel', $error);
    http_response_code(500);
    exit('No se pudieron cargar tus hogares. Inténtalo en unos minutos.');
}

$hogares = $datos['hogares'];
$titular_de_alguno = false;
foreach ($hogares as $hogar) {
    if ($hogar['rol'] === 'titular') {
        $titular_de_alguno = true;
    }
}

function texto_lectura($equipo)
{
    if ($equipo['ts'] === null) {
        return 'Esperando la primera lectura';
    }
    $partes = ['Gas ' . number_format($equipo['gas'], 0, ',', '.')];
    if ($equipo['temperatura'] !== null) {
        $partes[] = number_format($equipo['temperatura'], 1, ',', '.') . ' °C';
    }
    if ($equipo['humedad'] !== null) {
        $partes[] = number_format($equipo['humedad'], 0, ',', '.') . ' %';
    }
    return implode(' · ', $partes);
}

encabezado('Mis hogares', $usuario, 'panel');
?>
<header class="pagina-cabecera pagina-cabecera-acciones">
    <div>
        <h1>Mis hogares</h1>
        <p class="subtitulo">Hola, <?= e($usuario['nombre']) ?>.</p>
    </div>
    <div class="acciones">
        <?php if ($titular_de_alguno): ?>
        <a class="boton boton-principal" href="vincular.php">Agregar equipo</a>
        <?php endif; ?>
        <a class="boton" href="hogar.php">Nuevo hogar</a>
    </div>
</header>

<?php if (!$hogares): ?>
<section class="vacio-grande">
    <h2>Todavía no tienes hogares</h2>
    <p>Crea el hogar donde está el detector (por ejemplo, "Casa de mamá") y después vincula el equipo con el código de su caja.</p>
    <a class="boton boton-principal" href="hogar.php">Crear mi primer hogar</a>
</section>
<?php endif; ?>

<div class="hogares" id="hogares">
<?php foreach ($hogares as $hogar): ?>
    <section class="hogar" aria-labelledby="hogar-<?= $hogar['id'] ?>">
        <div class="hogar-cabecera">
            <div>
                <h2 id="hogar-<?= $hogar['id'] ?>"><?= e($hogar['nombre']) ?></h2>
                <p class="subtitulo">
                    <?= $hogar['persona_nombre'] ? 'Vive aquí: ' . e($hogar['persona_nombre']) . ' · ' : '' ?>
                    <?= $hogar['rol'] === 'titular' ? 'Eres titular' : 'Eres familiar (solo lectura)' ?>
                </p>
            </div>
            <a class="enlace" href="hogar.php?id=<?= $hogar['id'] ?>"><?= $hogar['rol'] === 'titular' ? 'Administrar hogar' : 'Ver hogar' ?></a>
        </div>

        <?php if (!$hogar['equipos']): ?>
        <p class="hogar-vacio">
            Sin equipos.
            <?php if ($hogar['rol'] === 'titular'): ?>
            <a href="vincular.php?hogar=<?= $hogar['id'] ?>">Agrega el detector con el código de su caja.</a>
            <?php endif; ?>
        </p>
        <?php else: ?>
        <ul class="equipos">
            <?php foreach ($hogar['equipos'] as $equipo): ?>
            <li>
                <a class="equipo" href="dispositivo.php?id=<?= $equipo['id'] ?>" data-equipo="<?= $equipo['id'] ?>" data-estado="<?= e($equipo['estado']) ?>">
                    <span class="equipo-nombre"><?= e($equipo['nombre']) ?></span>
                    <span class="equipo-estado"><span class="punto" aria-hidden="true"></span><span class="equipo-estado-texto"><?= e($equipo['estado_texto']) ?></span></span>
                    <span class="equipo-lectura"><?= e(texto_lectura($equipo)) ?></span>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>
<?php
pie(['js/panel.js']);
