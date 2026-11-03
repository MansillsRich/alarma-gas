<?php
// =====================================================================
//  dispositivo.php - Dashboard de un equipo (solo para miembros del hogar)
//  js/dashboard.js lo actualiza cada 2 s con api.php
// =====================================================================
require_once __DIR__ . '/../plantilla.php';

$usuario = exigir_sesion();
$dispositivo_id = (int) ($_GET['id'] ?? 0);

try {
    $bd = conectar_bd();
    $equipo = dispositivo_del_usuario($bd, $usuario['id'], $dispositivo_id);
} catch (mysqli_sql_exception $error) {
    registrar_error('dispositivo', $error);
    http_response_code(500);
    exit('No se pudo cargar el equipo. Inténtalo en unos minutos.');
}

if (!$equipo) {
    http_response_code(404);
    encabezado('Equipo no encontrado', $usuario, 'panel');
    echo '<section class="vacio-grande"><h1>Equipo no encontrado</h1><p>No existe o no pertenece a ninguno de tus hogares.</p><a class="boton" href="panel.php">Volver a mis hogares</a></section>';
    pie();
    exit;
}

encabezado($equipo['nombre'] . ' · ' . $equipo['hogar_nombre'], $usuario, 'panel', 'pagina-equipo');
?>
<div id="tablero" data-dispositivo="<?= (int) $equipo['id'] ?>" data-temp-alerta="<?= (int) TEMP_ALERTA ?>">

<header class="encabezado">
    <div>
        <p class="migas"><a href="panel.php">Mis hogares</a> / <a href="hogar.php?id=<?= (int) $equipo['hogar_id'] ?>"><?= e($equipo['hogar_nombre']) ?></a></p>
        <h1><?= e($equipo['nombre']) ?></h1>
        <p class="subtitulo">Detector de gas, temperatura y humedad</p>
    </div>
    <p class="conexion" id="conexion" data-estado="cargando">
        <span class="conexion-punto" aria-hidden="true"></span>
        <span id="conexion-texto">Conectando…</span>
    </p>
</header>

<section class="estado" id="estado" data-estado="cargando" role="status" aria-live="polite">
    <svg class="estado-icono" aria-hidden="true"><use id="estado-uso" href="#i-reloj"></use></svg>
    <div>
        <h2 id="estado-titulo">Cargando datos</h2>
        <p id="estado-detalle">Consultando el último estado del equipo.</p>
    </div>
</section>

<section class="emergencia" id="emergencia" hidden aria-label="Llamadas de emergencia">
    <a class="boton-llamar" href="tel:132">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong>Bomberos</strong> 132</span>
    </a>
    <?php if ($equipo['persona_telefono']): ?>
    <a class="boton-llamar" href="<?= e(enlace_telefono($equipo['persona_telefono'])) ?>">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong><?= e($equipo['persona_nombre'] ?: 'Persona en casa') ?></strong> <?= e($equipo['persona_telefono']) ?></span>
    </a>
    <?php endif; ?>
    <a class="boton-llamar boton-llamar-secundario" href="tel:131">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong>SAMU</strong> 131</span>
    </a>
</section>

<section class="lecturas" aria-label="Lecturas actuales">
    <figure class="medidor">
        <svg id="medidor" viewBox="0 0 240 200" role="img" aria-labelledby="medidor-titulo">
            <title id="medidor-titulo">Nivel de gas</title>
            <path id="medidor-pista" class="medidor-pista"/>
            <path id="medidor-zona" class="medidor-zona"/>
            <path id="medidor-arco" class="medidor-arco"/>
            <g id="medidor-marcas"></g>
            <line id="medidor-umbral" class="medidor-umbral"/>
            <g id="medidor-aguja" class="medidor-aguja">
                <path d="M117 118 L120 36 L123 118 Z"/>
            </g>
            <circle cx="120" cy="118" r="8" class="medidor-eje"/>
            <text id="medidor-valor" class="medidor-valor" x="120" y="166" text-anchor="middle">–</text>
            <text class="medidor-unidad" x="120" y="188" text-anchor="middle">nivel de gas</text>
        </svg>
        <figcaption id="medidor-nota">Lectura del sensor MQ-2 en escala de 0 a 4.095.</figcaption>
    </figure>

    <dl class="datos">
        <div class="dato">
            <dt>Temperatura</dt>
            <dd id="temperatura">–</dd>
        </div>
        <div class="dato">
            <dt>Humedad</dt>
            <dd id="humedad">–</dd>
        </div>
        <div class="dato">
            <dt>Última lectura</dt>
            <dd id="ultima-lectura">–</dd>
        </div>
        <div class="dato dato-menor">
            <dt>Señal WiFi</dt>
            <dd id="senal">–</dd>
        </div>
        <div class="dato dato-menor">
            <dt>Código del equipo</dt>
            <dd><?= e($equipo['serial']) ?></dd>
        </div>
    </dl>
</section>

<section class="historial" aria-labelledby="historial-titulo">
    <div class="historial-cabecera">
        <h2 id="historial-titulo">Historial</h2>
        <fieldset class="rango">
            <legend class="oculto">Rango de tiempo</legend>
            <label><input type="radio" name="rango" value="15" checked><span>15 min</span></label>
            <label><input type="radio" name="rango" value="60"><span>1 hora</span></label>
            <label><input type="radio" name="rango" value="360"><span>6 horas</span></label>
            <label><input type="radio" name="rango" value="1440"><span>24 horas</span></label>
        </fieldset>
    </div>

    <div class="graficos">
        <figure class="grafico">
            <figcaption>
                <h3>Temperatura</h3>
                <p>Grados Celsius, promedio por tramo</p>
            </figcaption>
            <div class="lienzo">
                <canvas id="grafico-temperatura" role="img" aria-label="Gráfico de temperatura en el tiempo"></canvas>
                <p class="vacio" hidden>Sin lecturas en este rango.</p>
            </div>
        </figure>
        <figure class="grafico">
            <figcaption>
                <h3>Nivel de gas</h3>
                <p>Máximo por tramo y umbral de alerta</p>
            </figcaption>
            <div class="lienzo">
                <canvas id="grafico-gas" role="img" aria-label="Gráfico del nivel de gas en el tiempo"></canvas>
                <p class="vacio" hidden>Sin lecturas en este rango.</p>
            </div>
        </figure>
    </div>

    <details class="tabla">
        <summary>Ver las últimas 20 lecturas en una tabla</summary>
        <div class="tabla-contenedor">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Hora</th>
                        <th scope="col">Gas</th>
                        <th scope="col">Temperatura</th>
                        <th scope="col">Humedad</th>
                        <th scope="col">Estado</th>
                    </tr>
                </thead>
                <tbody id="tabla-lecturas"></tbody>
            </table>
        </div>
    </details>
</section>

<section class="eventos" aria-labelledby="eventos-titulo">
    <h2 id="eventos-titulo">Eventos recientes</h2>
    <ol id="eventos" class="lista-eventos"></ol>
    <p id="eventos-vacio" class="eventos-vacio">Todavía no hay eventos. Aquí aparecerán las detecciones de gas, los cortes de conexión y los reinicios del equipo.</p>
</section>

<?php if ($equipo['rol'] === 'titular'): ?>
<section class="ajustes" aria-labelledby="ajustes-titulo">
    <h2 id="ajustes-titulo">Ajustes del equipo</h2>
    <div class="ajustes-grilla">
        <form method="post" action="hogar.php?id=<?= (int) $equipo['hogar_id'] ?>" class="formulario formulario-linea">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="renombrar">
            <input type="hidden" name="volver" value="equipo">
            <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
            <label for="nombre_equipo">Nombre del equipo</label>
            <input id="nombre_equipo" name="nombre_equipo" maxlength="60" value="<?= e($equipo['nombre']) ?>">
            <button type="submit" class="boton">Guardar nombre</button>
        </form>
        <div>
            <p class="ajustes-etiqueta">Desvincular</p>
            <p class="ayuda">El hogar deja de ver sus datos y el equipo queda libre para que otra cuenta lo agregue con el código o el QR de su caja.</p>
            <form method="post" action="hogar.php?id=<?= (int) $equipo['hogar_id'] ?>" onsubmit="return confirm('¿Desvincular este equipo? Este hogar dejará de ver sus datos.');">
                <?= campo_csrf() ?>
                <input type="hidden" name="accion" value="desvincular">
                <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
                <button type="submit" class="boton boton-peligro">Desvincular equipo</button>
            </form>
        </div>
    </div>
</section>
<?php endif; ?>

</div>
<?php
pie(['vendor/chart.umd.min.js', 'js/dashboard.js']);
