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
    <div class="encabezado-acciones">
        <p class="conexion" id="conexion" data-estado="cargando">
            <span class="conexion-punto" aria-hidden="true"></span>
            <span id="conexion-texto">Conectando…</span>
        </p>
    </div>
</header>

<button type="button" class="boton-michi" id="abrir-ayuda" aria-haspopup="dialog" aria-controls="ayuda" aria-expanded="false" aria-label="Michi, ayuda">
    <span>Michi</span>
</button>

<dialog class="ventana-ayuda" id="ayuda" aria-labelledby="ayuda-titulo">
<div class="ventana-contenido">
    <div class="ventana-cabecera">
        <div class="michi-cabecera">
            <svg class="michi" id="michi" viewBox="0 0 64 64" aria-hidden="true"></svg>
            <div>
                <h2 id="ayuda-titulo">Michi</h2>
                <p class="michi-subtitulo">Asistente de ayuda</p>
                <button type="button" class="enlace-boton cambiar-asistente" id="cambiar-asistente" aria-expanded="false" aria-controls="menu-asistentes">Cambiar asistente</button>
            </div>
        </div>
        <button type="button" class="boton-cerrar" id="cerrar-ayuda" aria-label="Cerrar ayuda">
            <svg class="icono" aria-hidden="true"><use href="#i-cerrar"></use></svg>
        </button>
    </div>

    <!-- Asistentes: cada botón guarda su carita; ayuda.js la copia a la cabecera y al botón flotante -->
    <div class="menu-asistentes" id="menu-asistentes" hidden>
        <button type="button" class="asistente-opcion" data-nombre="Michi" data-emoji="🐱">
            <svg class="michi" viewBox="0 0 64 64" aria-hidden="true">
                <path class="michi-pelo" d="M9 30 13 5l16 11zM55 30 51 5 35 16z"/>
                <path class="michi-oreja" d="M13.5 24 15.5 10l9 6.5zM50.5 24 48.5 10l-9 6.5z"/>
                <ellipse class="michi-pelo" cx="32" cy="36" rx="24" ry="21"/>
                <path class="michi-raya" d="M23 18q2.5 4 0 8M41 18q-2.5 4 0 8M8.5 35h6M9 40.5h5M55.5 35h-6M55 40.5h-5"/>
                <path class="michi-blanco" d="M30 16q-3 16-10 30 12 13 24 0-7-14-10-30z"/>
                <ellipse class="michi-blanco" cx="32" cy="47" rx="11" ry="8"/>
                <circle class="michi-iris" cx="22" cy="34" r="6.5"/>
                <circle class="michi-iris" cx="42" cy="34" r="6.5"/>
                <circle class="michi-pupila" cx="22" cy="34" r="5"/>
                <circle class="michi-pupila" cx="42" cy="34" r="5"/>
                <circle class="michi-brillo" cx="20" cy="32" r="1.6"/>
                <circle class="michi-brillo" cx="40" cy="32" r="1.6"/>
                <rect class="michi-parpado" x="15" y="27" width="14" height="14" rx="7"/>
                <rect class="michi-parpado" x="35" y="27" width="14" height="14" rx="7"/>
                <path class="michi-nariz" d="M29.5 42h5L32 44.5z"/>
                <path class="michi-boca" d="M32 44.5q-1.5 3-5 1.5M32 44.5q1.5 3 5 1.5"/>
                <path class="michi-bigote" d="M23 46 5 43M23 48.5 5 50M41 46l18-3M41 48.5l18 1.5"/>
            </svg>
            <span>Michi</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Doggo" data-emoji="🐶">
            <svg class="michi" viewBox="0 0 64 64" aria-hidden="true">
                <path class="doggo-oreja" d="M15 13Q3 15 2 32q0 15 7 18 6 1 8-5l3-26q-1-6-5-6zM49 13q12 2 13 19 0 15-7 18-6 1-8-5l-3-26q1-6 5-6z"/>
                <ellipse class="doggo-pelo" cx="32" cy="36" rx="22" ry="21"/>
                <ellipse class="doggo-mancha" cx="43" cy="31" rx="9.5" ry="9"/>
                <ellipse class="doggo-hocico" cx="32" cy="47" rx="12" ry="9"/>
                <circle class="michi-iris" cx="22" cy="34" r="6.5"/>
                <circle class="michi-iris" cx="42" cy="34" r="6.5"/>
                <circle class="michi-pupila" cx="22" cy="34" r="5"/>
                <circle class="michi-pupila" cx="42" cy="34" r="5"/>
                <circle class="michi-brillo" cx="20" cy="32" r="1.6"/>
                <circle class="michi-brillo" cx="40" cy="32" r="1.6"/>
                <rect class="michi-parpado doggo-pelo" x="15" y="27" width="14" height="14" rx="7"/>
                <rect class="michi-parpado doggo-mancha" x="35" y="27" width="14" height="14" rx="7"/>
                <path class="asistente-lengua" d="M29.5 49.5h5q0 6-2.5 6t-2.5-6z"/>
                <ellipse class="michi-pupila" cx="32" cy="43" rx="4" ry="3"/>
                <path class="michi-boca" d="M32 46q-1.5 3-5 1.5M32 46q1.5 3 5 1.5"/>
            </svg>
            <span>Doggo</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Canario" data-emoji="🐤">
            <svg class="michi" viewBox="0 0 64 64" aria-hidden="true">
                <path class="canario-pluma" d="M27 17q-4-9 2-13 0 7 4 10zM33 15q2-9 10-9-4 4-4 10z"/>
                <ellipse class="canario-pluma" cx="32" cy="36" rx="22" ry="22"/>
                <circle class="canario-mejilla" cx="16.5" cy="45" r="4"/>
                <circle class="canario-mejilla" cx="47.5" cy="45" r="4"/>
                <circle class="michi-iris" cx="22" cy="34" r="6.5"/>
                <circle class="michi-iris" cx="42" cy="34" r="6.5"/>
                <circle class="michi-pupila" cx="22" cy="34" r="5"/>
                <circle class="michi-pupila" cx="42" cy="34" r="5"/>
                <circle class="michi-brillo" cx="20" cy="32" r="1.6"/>
                <circle class="michi-brillo" cx="40" cy="32" r="1.6"/>
                <rect class="michi-parpado canario-pluma" x="15" y="27" width="14" height="14" rx="7"/>
                <rect class="michi-parpado canario-pluma" x="35" y="27" width="14" height="14" rx="7"/>
                <path class="canario-pico-bajo" d="M28 46.5h8L32 51z"/>
                <path class="canario-pico" d="M25.5 41.5h13L32 47.5z"/>
            </svg>
            <span>Canario</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Rata" data-emoji="🐭">
            <svg class="michi" viewBox="0 0 64 64" aria-hidden="true">
                <circle class="rata-pelo" cx="14" cy="17" r="11.5"/>
                <circle class="rata-pelo" cx="50" cy="17" r="11.5"/>
                <circle class="rata-oreja" cx="14" cy="17" r="7.5"/>
                <circle class="rata-oreja" cx="50" cy="17" r="7.5"/>
                <ellipse class="rata-pelo" cx="32" cy="38" rx="21" ry="19"/>
                <ellipse class="rata-hocico" cx="32" cy="47" rx="9.5" ry="7.5"/>
                <circle class="michi-iris" cx="22" cy="34" r="6.5"/>
                <circle class="michi-iris" cx="42" cy="34" r="6.5"/>
                <circle class="michi-pupila" cx="22" cy="34" r="5"/>
                <circle class="michi-pupila" cx="42" cy="34" r="5"/>
                <circle class="michi-brillo" cx="20" cy="32" r="1.6"/>
                <circle class="michi-brillo" cx="40" cy="32" r="1.6"/>
                <rect class="michi-parpado rata-pelo" x="15" y="27" width="14" height="14" rx="7"/>
                <rect class="michi-parpado rata-pelo" x="35" y="27" width="14" height="14" rx="7"/>
                <path class="rata-diente" d="M30 49.5h4v4.5h-4zM32 49.5v4.5"/>
                <ellipse class="rata-nariz" cx="32" cy="43" rx="3.2" ry="2.4"/>
                <path class="michi-boca" d="M32 45.5q-1.5 3-5 1.5M32 45.5q1.5 3 5 1.5"/>
                <path class="michi-bigote" d="M24 46 6 42M24 48.5 6 50M40 46l18-4M40 48.5l18 1.5"/>
            </svg>
            <span>Rata</span>
        </button>
    </div>

    <div id="ayuda-chat">
        <div class="chat" id="chat-mensajes" role="log" aria-live="polite"></div>
        <button type="button" class="enlace-boton chat-limpiar" id="limpiar-chat">Limpiar chat</button>
        <p class="chat-titulo-opciones">Elige una pregunta:</p>
        <div class="chat-opciones" id="chat-opciones"></div>
        <button type="button" class="boton boton-chico chat-ver-mas" id="ver-mas">Ver más</button>
        <?php if ((int) SOPORTE_CHAT_ID !== 0): ?>
        <button type="button" class="boton boton-chico chat-ver-mas" id="abrir-soporte">Soporte en vivo</button>
        <?php endif; ?>
    </div>

    <?php if ((int) SOPORTE_CHAT_ID !== 0): ?>
    <div id="ayuda-soporte" hidden>
        <button type="button" class="enlace-boton chat-volver" id="volver-soporte">&larr; Volver a Michi</button>
        <p class="ayuda">Escríbele al equipo técnico y te responderemos aquí mismo apenas podamos. También puedes usar los comandos del bot de Telegram: /estado, /resumen y /ayuda.</p>
        <div class="chat" id="soporte-mensajes" role="log" aria-live="polite"></div>
        <form class="soporte-form" id="soporte-form">
            <?= campo_csrf() ?>
            <label for="soporte-texto" class="oculto">Mensaje para soporte</label>
            <textarea id="soporte-texto" name="texto" rows="2" maxlength="1000" required placeholder="Escribe tu mensaje…"></textarea>
            <button type="submit" class="boton boton-chico">Enviar</button>
        </form>
        <p class="ayuda soporte-error" id="soporte-error" role="alert"></p>
    </div>
    <?php endif; ?>

    <div id="ayuda-guia" hidden>
        <button type="button" class="enlace-boton chat-volver" id="volver-chat">&larr; Volver al chat</button>
        <h3>Estados del detector</h3>
        <dl class="ayuda-estados">
            <div><dt>Normal</dt><dd>El aire está bien y el equipo envía datos.</dd></div>
            <div><dt>Calentando sensor</dt><dd>El equipo se acaba de encender. El sensor de gas tarda unos 2 minutos en estabilizarse y en ese tiempo no da alertas.</dd></div>
            <div><dt>Gas detectado</dt><dd>El nivel de gas pasó el umbral de alerta. Aparecen botones para llamar a Bomberos, a la persona de la casa y al SAMU.</dd></div>
            <div><dt>Temperatura alta</dt><dd>La temperatura llegó a <?= (int) TEMP_ALERTA ?> °C o más.</dd></div>
            <div><dt>Sin conexión</dt><dd>El equipo dejó de enviar datos. Revisa que esté enchufado y que el WiFi de la casa funcione.</dd></div>
        </dl>

        <h3>Si se detecta gas</h3>
        <ol class="ayuda-pasos">
            <li>Abrir puertas y ventanas.</li>
            <li>No encender luces, fósforos ni aparatos eléctricos.</li>
            <li>Cerrar la llave del gas, solo si es seguro hacerlo.</li>
            <li>Si nadie responde en la casa, llamar a Bomberos (132).</li>
        </ol>

        <h3>Partes del panel</h3>
        <ul class="ayuda-lista">
            <li><strong>Medidor:</strong> nivel de gas de 0 a 4.095. La marca indica el umbral de alerta.</li>
            <li><strong>Historial:</strong> temperatura y gas en los últimos 15 minutos, 1 hora, 6 horas o 24 horas.</li>
            <li><strong>Eventos recientes:</strong> alertas, cortes de conexión y reinicios del equipo.</li>
        </ul>
        <p class="ayuda">El panel se actualiza solo cada 2 segundos. Para recibir avisos por Telegram y llamadas telefónicas de emergencia en el celular, configúralos desde <a href="perfil.php">Perfil</a>.</p>
    </div>
</div>
</dialog>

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
pie(['vendor/chart.umd.min.js', 'js/dashboard.js', 'js/preguntas.js', 'js/ayuda.js']);
