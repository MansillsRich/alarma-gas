<?php
// =====================================================================
//  panel.php - "Mis hogares": cada hogar con el estado visual de sus equipos.
//  js/panel.js actualiza los estados cada 5 s sin recargar la página.
// =====================================================================
require_once __DIR__ . '/../plantilla.php';
require_once __DIR__ . '/../equipos.php';
require_once __DIR__ . '/../familia.php';

$usuario = exigir_sesion();

try {
    $bd = conectar_bd();
    $datos = hogares_con_equipos($bd, $usuario['id']);
    $invitaciones = invitaciones_para_mi($bd, $usuario['id']);
    // Solicitudes por aprobar en mis hogares y las mías que siguen en espera
    $por_aprobar = consultar_todas(
        $bd,
        'SELECT h.id, h.nombre, COUNT(*) AS n FROM solicitudes_hogar s
         JOIN hogares h ON h.id = s.hogar_id
         JOIN miembros_hogar m ON m.hogar_id = h.id AND m.usuario_id = ? AND m.rol = \'titular\'
         GROUP BY h.id, h.nombre ORDER BY h.nombre',
        'i',
        [$usuario['id']]
    );
    $en_espera = consultar_todas(
        $bd,
        'SELECT h.nombre FROM solicitudes_hogar s JOIN hogares h ON h.id = s.hogar_id WHERE s.usuario_id = ? ORDER BY h.nombre',
        'i',
        [$usuario['id']]
    );
} catch (mysqli_sql_exception $error) {
    registrar_error('panel', $error);
    http_response_code(500);
    exit('No se pudieron cargar tus hogares. Inténtalo en unos minutos.');
}

$hogares = $datos['hogares'];

function resumen_aire_equipo($equipo)
{
    if ($equipo['ts'] === null) {
        return 'Sin lecturas aún';
    }
    $gas = (int) ($equipo['gas'] ?? 0);
    $umbral = max(1, (int) ($equipo['umbral'] ?? 700));
    if ($equipo['estado'] === 'peligro' || $gas >= $umbral) {
        return '¡Gas sobre límite!';
    }
    if ($gas >= (int) round($umbral * 0.65)) {
        return 'Aire en precaución';
    }
    return 'Aire limpio';
}

encabezado('Mis hogares', $usuario, 'panel');
?>
<header class="pagina-cabecera panel-hero">
    <div class="panel-hero-marca">
        <?= logo_gassafe('icono', 'panel-hero-icono') ?>
        <div>
            <h1>Mis hogares</h1>
            <p class="subtitulo">Hola, <strong><?= e($usuario['nombre']) ?></strong>. Aquí ves la seguridad y el clima de tu familia en vivo.</p>
        </div>
    </div>
    <div class="acciones">
        <a class="boton boton-principal" href="vincular.php">+ Agregar equipo</a>
        <a class="boton" href="hogar.php">Nuevo hogar</a>
    </div>
</header>

<?php foreach ($invitaciones as $inv): ?>
<section class="tarjeta invitacion-pendiente" aria-label="Invitación familiar">
    <p><strong><?= e($inv['creador_nombre'] ?: 'Un titular') ?></strong> te invita a sumarte como familiar a <strong><?= e($inv['hogar_nombre']) ?></strong>. Vence el <?= e(date('d/m', (int) $inv['expira_ts'])) ?>.</p>
    <div class="acciones">
        <form method="post" action="invitacion.php">
            <?= campo_csrf() ?>
            <input type="hidden" name="invitacion_id" value="<?= (int) $inv['id'] ?>">
            <input type="hidden" name="accion" value="aceptar">
            <button type="submit" class="boton boton-principal boton-chico">Aceptar</button>
        </form>
        <form method="post" action="invitacion.php">
            <?= campo_csrf() ?>
            <input type="hidden" name="invitacion_id" value="<?= (int) $inv['id'] ?>">
            <input type="hidden" name="accion" value="rechazar">
            <button type="submit" class="boton boton-chico">Rechazar</button>
        </form>
    </div>
</section>
<?php endforeach; ?>
<?php foreach ($por_aprobar as $pendiente): ?>
<p class="aviso aviso-info" role="status">
    <?= (int) $pendiente['n'] === 1 ? 'Hay 1 persona que pide' : 'Hay ' . (int) $pendiente['n'] . ' personas que piden' ?>
    unirse a <strong><?= e($pendiente['nombre']) ?></strong>.
    <a href="hogar.php?id=<?= (int) $pendiente['id'] ?>">Revisar solicitudes</a>
</p>
<?php endforeach; ?>
<?php foreach ($en_espera as $espera): ?>
<p class="aviso aviso-info" role="status">Tu solicitud para unirte a <strong><?= e($espera['nombre']) ?></strong> está esperando que el titular la apruebe.</p>
<?php endforeach; ?>

<?php if (!$hogares): ?>
<section class="tarjeta vacio-grande vacio-centrado">
    <?= logo_gassafe('completo', 'vacio-logo', NOMBRE_SITIO) ?>
    <h2>Comienza protegiendo tu primer hogar</h2>
    <p>Escanea el código QR que viene en la caja de tu detector GasSafe con la cámara del celular, o escribe su código: crearemos tu hogar en el mismo paso.</p>
    <div class="acciones acciones-centradas">
        <a class="boton boton-principal" href="vincular.php">Agregar mi detector</a>
        <a class="boton" href="hogar.php">Solo crear un hogar</a>
    </div>
</section>
<?php endif; ?>

<div class="hogares" id="hogares">
<?php foreach ($hogares as $hogar): ?>
    <section class="hogar tarjeta" aria-labelledby="hogar-<?= (int) $hogar['id'] ?>">
        <div class="hogar-cabecera">
            <div class="hogar-titulo-grupo">
                <span class="hogar-icono" aria-hidden="true"><svg class="icono"><use href="#i-hogar"/></svg></span>
                <div>
                    <h2 id="hogar-<?= (int) $hogar['id'] ?>"><?= e($hogar['nombre']) ?></h2>
                    <p class="subtitulo">
                        <?= $hogar['persona_nombre'] ? 'Vive aquí: <a href="persona.php?hogar=' . (int) $hogar['id'] . '"><strong>' . e($hogar['persona_nombre']) . '</strong></a> · ' : '' ?>
                        <?= $hogar['rol'] === 'titular' ? 'Titular' : 'Familiar' ?>
                    </p>
                </div>
            </div>
            <a class="boton boton-chico" href="hogar.php?id=<?= (int) $hogar['id'] ?>"><?= $hogar['rol'] === 'titular' ? 'Administrar hogar' : 'Ver detalles' ?></a>
        </div>

        <?php if (!$hogar['equipos']): ?>
        <p class="hogar-vacio">
            Este hogar todavía no tiene detectores conectados.
            <?php if ($hogar['rol'] === 'titular'): ?>
            <a href="vincular.php?hogar=<?= (int) $hogar['id'] ?>">Agrega un detector con el código de su caja.</a>
            <?php endif; ?>
        </p>
        <?php else: ?>
        <ul class="equipos">
            <?php foreach ($hogar['equipos'] as $equipo): ?>
            <li>
                <a class="equipo" href="dispositivo.php?id=<?= (int) $equipo['id'] ?>" data-equipo="<?= (int) $equipo['id'] ?>" data-estado="<?= e($equipo['estado']) ?>">
                    <div class="equipo-arriba">
                        <span class="equipo-nombre"><?= e($equipo['nombre']) ?></span>
                        <span class="equipo-estado"><span class="punto" aria-hidden="true"></span><span class="equipo-estado-texto"><?= e($equipo['estado_texto']) ?></span></span>
                    </div>
                    <div class="equipo-chips">
                        <span class="equipo-chip equipo-chip-aire">
                            <svg class="icono" aria-hidden="true"><use href="#i-escudo"/></svg>
                            <strong class="equipo-aire-texto"><?= e(resumen_aire_equipo($equipo)) ?></strong>
                        </span>
                        <span class="equipo-chip equipo-chip-temp">
                            <svg class="icono" aria-hidden="true"><use href="#i-termometro"/></svg>
                            <strong class="equipo-temp-texto"><?= $equipo['temperatura'] !== null ? e(number_format($equipo['temperatura'], 1, ',', '.') . ' °C') : '– °C' ?></strong>
                        </span>
                        <span class="equipo-chip equipo-chip-hum">
                            <svg class="icono" aria-hidden="true"><use href="#i-gota"/></svg>
                            <strong class="equipo-hum-texto"><?= $equipo['humedad'] !== null ? e(number_format($equipo['humedad'], 0, ',', '.') . ' %') : '– %' ?></strong>
                        </span>
                    </div>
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
