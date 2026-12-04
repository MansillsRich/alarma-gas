<?php
// =====================================================================
//  dispositivo.php - Panel visual en vivo de un detector GasSafe
//  js/dashboard.js lo actualiza automáticamente cada 2 s con api.php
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
    echo '<section class="tarjeta vacio-grande"><h1>Equipo no encontrado</h1><p>No existe o no pertenece a ninguno de tus hogares.</p><a class="boton boton-principal" href="panel.php">Volver a mis hogares</a></section>';
    pie();
    exit;
}

encabezado($equipo['nombre'] . ' · ' . $equipo['hogar_nombre'], $usuario, 'panel', 'pagina-equipo');
?>
<div id="tablero" data-dispositivo="<?= (int) $equipo['id'] ?>" data-temp-alerta="<?= (int) TEMP_ALERTA ?>">

<header class="encabezado">
    <div class="encabezado-principal">
        <p class="migas"><a href="panel.php">Mis hogares</a> / <a href="hogar.php?id=<?= (int) $equipo['hogar_id'] ?>"><?= e($equipo['hogar_nombre']) ?></a></p>
        <div class="encabezado-marca-fila">
            <?= logo_gassafe('icono', 'encabezado-emblema') ?>
            <div>
                <h1><?= e($equipo['nombre']) ?></h1>
                <p class="subtitulo">Monitoreo en tiempo real de aire, temperatura y humedad</p>
            </div>
        </div>
    </div>
    <div class="encabezado-acciones">
        <p class="conexion" id="conexion" data-estado="cargando">
            <span class="conexion-punto" aria-hidden="true"></span>
            <span id="conexion-texto">Conectando…</span>
        </p>
        <button type="button" class="boton-ayuda-chip" data-ayuda-clave="en-vivo">
            <svg class="icono" aria-hidden="true"><use href="#i-ayuda"/></svg>
            <span>Explicar datos</span>
        </button>
    </div>
</header>

<section class="estado" id="estado" data-estado="cargando" role="status" aria-live="polite">
    <svg class="estado-icono" aria-hidden="true"><use id="estado-uso" href="#i-reloj"></use></svg>
    <div class="estado-cuerpo">
        <h2 id="estado-titulo">Cargando estado…</h2>
        <p id="estado-detalle">Consultando las lecturas actuales del detector.</p>
    </div>
</section>

<section class="emergencia" id="emergencia" hidden aria-label="Llamadas de emergencia">
    <a class="boton-llamar" href="tel:132">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong>Llamar a Bomberos</strong> · 132</span>
    </a>
    <?php if ($equipo['persona_telefono']): ?>
    <a class="boton-llamar" href="<?= e(enlace_telefono($equipo['persona_telefono'])) ?>">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong><?= e($equipo['persona_nombre'] ?: 'Persona en casa') ?></strong> · <?= e($equipo['persona_telefono']) ?></span>
    </a>
    <?php endif; ?>
    <a class="boton-llamar boton-llamar-secundario" href="tel:131">
        <svg class="icono" aria-hidden="true"><use href="#i-telefono"></use></svg>
        <span><strong>Llamar a SAMU</strong> · 131</span>
    </a>
</section>

<section class="lecturas" aria-label="Lecturas actuales">
    <figure class="tarjeta tarjeta-medidor medidor tarjeta-interactiva" data-alerta="no" data-nivel="normal" data-ir-a="card-grafico-gas" title="Haz clic para ver el historial de seguridad del aire">
        <div class="metrica-cabecera">
            <span class="metrica-etiqueta">
                <span class="icono-circulo icono-aire" aria-hidden="true"><svg class="icono"><use href="#i-escudo"/></svg></span>
                <strong>Seguridad del aire</strong>
            </span>
            <button type="button" class="boton-ayuda-icono" data-ayuda-clave="medidor" aria-label="¿Cómo se lee el medidor de gas?">
                <svg class="icono" aria-hidden="true"><use href="#i-ayuda"/></svg>
                <span>¿Qué es?</span>
            </button>
        </div>

        <svg id="medidor" viewBox="0 0 250 200" role="img" aria-labelledby="medidor-titulo">
            <title id="medidor-titulo">Estado del aire</title>
            <path id="medidor-pista" class="medidor-pista"/>
            <path id="medidor-zona" class="medidor-zona"/>
            <path id="medidor-arco" class="medidor-arco"/>
            <g id="medidor-marcas"></g>
            <line id="medidor-umbral" class="medidor-umbral"/>
            <g id="medidor-aguja" class="medidor-aguja">
                <path d="M121.5 118 L125 34 L128.5 118 Z"/>
            </g>
            <circle cx="125" cy="118" r="8.5" class="medidor-eje"/>
            <text id="medidor-numero" class="medidor-numero" x="125" y="145" text-anchor="middle">–</text>
            <text id="medidor-valor" class="medidor-valor" x="125" y="168" text-anchor="middle">–</text>
            <text id="medidor-unidad" class="medidor-unidad" x="125" y="190" text-anchor="middle">esperando datos</text>
        </svg>

        <div class="medidor-zonas-leyenda" aria-hidden="true">
            <span class="zona-pill zona-limpio">Aire limpio</span>
            <span class="zona-pill zona-atencion">Precaución</span>
            <span class="zona-pill zona-peligro">Peligro</span>
        </div>
        <figcaption id="medidor-nota" class="medidor-nota">
            <strong id="medidor-detalle">Conectando con el detector…</strong>
        </figcaption>
    </figure>

    <div class="tarjetas-metricas">
        <article class="tarjeta metrica-tarjeta metrica-destacada metrica-temp tarjeta-interactiva" id="tarjeta-temperatura" data-ir-a="card-grafico-temp" title="Haz clic para ir al gráfico de temperatura">
            <div class="metrica-cabecera">
                <span class="metrica-etiqueta">
                    <span class="icono-circulo icono-temp" aria-hidden="true"><svg class="icono"><use href="#i-termometro"/></svg></span>
                    <strong>Temperatura</strong>
                </span>
                <button type="button" class="boton-ayuda-icono" data-ayuda-clave="temperatura" aria-label="¿Qué indican Temperatura y Humedad?">
                    <svg class="icono" aria-hidden="true"><use href="#i-ayuda"/></svg>
                    <span>¿Qué es?</span>
                </button>
            </div>
            <div class="metrica-valor-fila">
                <strong class="metrica-numero" id="temperatura">–</strong>
                <span class="insignia" id="temperatura-estado">Cargando</span>
            </div>
            <div class="barra-progreso" aria-hidden="true">
                <span class="barra-relleno barra-temp" id="temperatura-barra" style="width: 0%"></span>
            </div>
            <p class="metrica-ayuda" id="temperatura-nota">Clima actual en la habitación</p>
        </article>

        <article class="tarjeta metrica-tarjeta metrica-destacada metrica-hum tarjeta-interactiva" id="tarjeta-humedad" data-ir-a="card-tabla-lecturas" title="Haz clic para ver las últimas lecturas detalladas">
            <div class="metrica-cabecera">
                <span class="metrica-etiqueta">
                    <span class="icono-circulo icono-hum" aria-hidden="true"><svg class="icono"><use href="#i-gota"/></svg></span>
                    <strong>Humedad</strong>
                </span>
            </div>
            <div class="metrica-valor-fila">
                <strong class="metrica-numero" id="humedad">–</strong>
                <span class="insignia" id="humedad-estado">Cargando</span>
            </div>
            <div class="barra-progreso" aria-hidden="true">
                <span class="barra-relleno barra-hum" id="humedad-barra" style="width: 0%"></span>
            </div>
            <p class="metrica-ayuda" id="humedad-nota">Confort ideal entre 35 % y 65 %</p>
        </article>

        <article class="tarjeta metrica-tarjeta metrica-compacta tarjeta-interactiva" data-ir-a="card-eventos" title="Haz clic para ver el registro de eventos">
            <span class="icono-circulo icono-neutro" aria-hidden="true"><svg class="icono"><use href="#i-reloj"/></svg></span>
            <div>
                <span class="metrica-sub">Última lectura</span>
                <strong class="metrica-corto" id="ultima-lectura">–</strong>
                <span class="metrica-micro">Se renueva cada 2 s</span>
            </div>
        </article>

        <article class="tarjeta metrica-tarjeta metrica-compacta tarjeta-interactiva" data-ir-a="card-eventos" title="Haz clic para ver el historial de conexión">
            <span class="icono-circulo icono-neutro" aria-hidden="true"><svg class="icono"><use href="#i-wifi"/></svg></span>
            <div>
                <span class="metrica-sub">Señal WiFi</span>
                <strong class="metrica-corto" id="senal">–</strong>
                <span class="metrica-micro" id="senal-detalle">Equipo <?= e($equipo['serial']) ?></span>
            </div>
        </article>
    </div>
</section>

<section class="historial" aria-labelledby="historial-titulo">
    <div class="historial-cabecera">
        <div class="seccion-titulo-ayuda">
            <h2 id="historial-titulo">Historial en el tiempo</h2>
            <button type="button" class="boton-ayuda-icono" data-ayuda-clave="historial">
                <svg class="icono" aria-hidden="true"><use href="#i-ayuda"/></svg>
                <span>¿Cómo leerlo?</span>
            </button>
        </div>
        <fieldset class="rango">
            <legend class="oculto">Rango de tiempo</legend>
            <label><input type="radio" name="rango" value="15" checked><span>15 min</span></label>
            <label><input type="radio" name="rango" value="60"><span>1 hora</span></label>
            <label><input type="radio" name="rango" value="360"><span>6 horas</span></label>
            <label><input type="radio" name="rango" value="1440"><span>24 horas</span></label>
        </fieldset>
    </div>

    <div class="graficos">
        <figure class="tarjeta tarjeta-grafico grafico" id="card-grafico-temp">
            <figcaption class="grafico-cabecera">
                <div class="grafico-titulo-fila">
                    <span class="icono-circulo icono-temp" aria-hidden="true"><svg class="icono"><use href="#i-termometro"/></svg></span>
                    <div>
                        <h3>Temperatura</h3>
                        <p>Cómo ha estado el clima en este período</p>
                    </div>
                </div>
                <div class="grafico-resumen">
                    <div class="resumen-dato"><span>Actual</span><strong id="resumen-temp-actual">–</strong></div>
                    <div class="resumen-dato"><span>Mínima</span><strong id="resumen-temp-min">–</strong></div>
                    <div class="resumen-dato"><span>Máxima</span><strong id="resumen-temp-max">–</strong></div>
                </div>
            </figcaption>
            <div class="lienzo">
                <canvas id="grafico-temperatura" role="img" aria-label="Gráfico de temperatura en el tiempo"></canvas>
                <p class="vacio" hidden>Todavía no hay lecturas en este tramo de tiempo.</p>
            </div>
        </figure>

        <figure class="tarjeta tarjeta-grafico grafico" id="card-grafico-gas">
            <figcaption class="grafico-cabecera">
                <div class="grafico-titulo-fila">
                    <span class="icono-circulo icono-aire" aria-hidden="true"><svg class="icono"><use href="#i-escudo"/></svg></span>
                    <div>
                        <h3>Seguridad del aire (Gas)</h3>
                        <p>Debajo de la línea roja punteada el aire es seguro</p>
                    </div>
                </div>
                <div class="grafico-resumen">
                    <div class="resumen-dato"><span>Período</span><strong id="resumen-gas-estado">–</strong></div>
                    <div class="resumen-dato"><span>Máximo</span><strong id="resumen-gas-max">–</strong></div>
                    <div class="resumen-dato"><span>Límite alerta</span><strong id="resumen-gas-umbral">–</strong></div>
                </div>
            </figcaption>
            <div class="lienzo">
                <canvas id="grafico-gas" role="img" aria-label="Gráfico del nivel de gas en el tiempo"></canvas>
                <p class="vacio" hidden>Todavía no hay lecturas en este tramo de tiempo.</p>
            </div>
        </figure>
    </div>

    <details class="tarjeta tabla" id="card-tabla-lecturas">
        <summary>Ver detalle de las últimas 20 lecturas registradas</summary>
        <div class="tabla-contenedor">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Hora</th>
                        <th scope="col">Estado del aire</th>
                        <th scope="col">Temperatura</th>
                        <th scope="col">Humedad</th>
                        <th scope="col">Lectura sensor</th>
                    </tr>
                </thead>
                <tbody id="tabla-lecturas"></tbody>
            </table>
        </div>
    </details>
</section>

<section class="tarjeta eventos" id="card-eventos" aria-labelledby="eventos-titulo">
    <div class="seccion-titulo-ayuda">
        <h2 id="eventos-titulo">Registro de eventos importantes</h2>
        <button type="button" class="boton-ayuda-icono" data-ayuda-clave="eventos">
            <svg class="icono" aria-hidden="true"><use href="#i-ayuda"/></svg>
            <span>¿Qué guarda?</span>
        </button>
    </div>
    <ol id="eventos" class="lista-eventos"></ol>
    <p id="eventos-vacio" class="eventos-vacio">Todo tranquilo: no se han registrado alertas ni cortes de conexión.</p>
</section>

<?php if ($equipo['rol'] === 'titular'): ?>
<section class="tarjeta ajustes" aria-labelledby="ajustes-titulo">
    <h2 id="ajustes-titulo">Ajustes del detector</h2>
    <div class="ajustes-grilla">
        <form method="post" action="hogar.php?id=<?= (int) $equipo['hogar_id'] ?>" class="formulario formulario-linea">
            <?= campo_csrf() ?>
            <input type="hidden" name="accion" value="renombrar">
            <input type="hidden" name="volver" value="equipo">
            <input type="hidden" name="dispositivo_id" value="<?= (int) $equipo['id'] ?>">
            <label for="nombre_equipo">Ubicación o nombre del detector</label>
            <input id="nombre_equipo" name="nombre_equipo" maxlength="60" value="<?= e($equipo['nombre']) ?>">
            <button type="submit" class="boton">Guardar nombre</button>
        </form>
        <div>
            <p class="ajustes-etiqueta">Desvincular detector</p>
            <p class="ayuda">Este hogar dejará de ver sus lecturas y el equipo quedará libre para agregarlo de nuevo con el código de su caja.</p>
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
