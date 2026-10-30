<?php
// =====================================================================
//  index.php - Dashboard de monitoreo de la alarma de gas
//  La página se arma aquí y js/dashboard.js la actualiza cada 2 s con api.php
// =====================================================================
require_once __DIR__ . '/../funciones.php';

$lugar = htmlspecialchars(NOMBRE_LUGAR, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $lugar ?> - Alarma de gas</title>
    <meta name="color-scheme" content="light dark">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M5 24a11 11 0 1 1 22 0' fill='none' stroke='%232a78d6' stroke-width='4' stroke-linecap='round'/%3E%3Cpath d='M16 24 22 13' stroke='%231d2a33' stroke-width='3' stroke-linecap='round'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="css/estilos.css">
</head>
<body data-temp-alerta="<?= (int) TEMP_ALERTA ?>">

<svg width="0" height="0" class="oculto" aria-hidden="true">
    <symbol id="i-ok" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16.5 9.5"/></symbol>
    <symbol id="i-peligro" viewBox="0 0 24 24"><path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5"/><path d="M12 17.2v.3"/></symbol>
    <symbol id="i-llave" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M7 12h10"/></symbol>
    <symbol id="i-reloj" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
    <symbol id="i-calor" viewBox="0 0 24 24"><path d="M10 14.5V5a2 2 0 1 1 4 0v9.5a4 4 0 1 1-4 0z"/><path d="M12 9v7"/></symbol>
    <symbol id="i-sin-senal" viewBox="0 0 24 24"><path d="M3 3l18 18"/><path d="M8.5 16.5a5 5 0 0 1 7 0"/><path d="M5 12.5a10 10 0 0 1 4-2.3"/><path d="M19 12.5a10 10 0 0 0-3.2-2"/><path d="M12 20h.01"/></symbol>
    <symbol id="i-reinicio" viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 2.4-5.7"/><path d="M4 4v4.5h4.5"/></symbol>
</svg>

<header class="encabezado">
    <div>
        <h1><?= $lugar ?></h1>
        <p class="subtitulo">Alarma de gas con corte automático de la llave de paso</p>
    </div>
    <p class="conexion" id="conexion" data-estado="cargando">
        <span class="conexion-punto" aria-hidden="true"></span>
        <span id="conexion-texto">Conectando…</span>
    </p>
</header>

<main>
    <section class="estado" id="estado" data-estado="cargando" role="status" aria-live="polite">
        <svg class="estado-icono" aria-hidden="true"><use id="estado-uso" href="#i-reloj"></use></svg>
        <div>
            <h2 id="estado-titulo">Cargando datos</h2>
            <p id="estado-detalle">Consultando el último estado del equipo.</p>
        </div>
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
                <dt>Llave de paso</dt>
                <dd id="valvula" class="dato-estado"><span>–</span></dd>
            </div>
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
                <dt>Equipo</dt>
                <dd id="dispositivo">–</dd>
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
                    <p>Máximo por tramo y umbral de alarma</p>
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
                            <th scope="col">Llave</th>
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
        <p id="eventos-vacio" class="eventos-vacio">Todavía no hay eventos. Aquí aparecerán las alarmas, rearmes y reinicios del equipo.</p>
    </section>
</main>

<footer class="pie">
    <p>Proyecto de Programación Robótica (TINF1121V), Universidad Católica de Temuco.</p>
</footer>

<script src="vendor/chart.umd.min.js"></script>
<script src="js/dashboard.js"></script>
</body>
</html>
