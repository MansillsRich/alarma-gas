<?php
// =====================================================================
//  Plantilla común: <head>, barra de navegación, marca GasSafe,
//  avisos, asistente contextual en todas las vistas y pie de página.
//  Uso:  encabezado('Título', $usuario, 'panel');  ...contenido...  pie();
// =====================================================================

require_once __DIR__ . '/sesion.php';

// Renderiza el isotipo o el logotipo completo de GasSafe adaptándose a modo claro/oscuro
function logo_gassafe($variante = 'icono', $clase = '', $alt = '')
{
    $clases = trim(($variante === 'completo' ? 'logo-gassafe-completo' : 'logo-gassafe-icono') . ' ' . $clase);
    if ($variante === 'completo') {
        return '<picture class="' . e($clases) . '">'
            . '<source srcset="img/logo-oscuro.png" media="(prefers-color-scheme: dark)">'
            . '<img src="img/logo-claro.png" alt="' . e($alt !== '' ? $alt : NOMBRE_SITIO) . '" width="180" height="178" decoding="async">'
            . '</picture>';
    }
    return '<picture class="' . e($clases) . '"' . ($alt === '' ? ' aria-hidden="true"' : '') . '>'
        . '<source srcset="img/icono-oscuro.png" media="(prefers-color-scheme: dark)">'
        . '<img src="img/icono-claro.png" alt="' . e($alt) . '" width="36" height="36" decoding="async">'
        . '</picture>';
}

function texto_marca_html()
{
    if (strcasecmp(NOMBRE_SITIO, 'GasSafe') === 0) {
        return '<span class="marca-texto"><span class="marca-gas">Gas</span><span class="marca-safe">Safe</span></span>';
    }
    return '<span class="marca-texto">' . e(NOMBRE_SITIO) . '</span>';
}

function vista_actual_nombre()
{
    $archivo = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'panel.php'), '.php');
    return preg_replace('/[^a-z0-9_-]/i', '', strtolower($archivo)) ?: 'panel';
}

function encabezado($titulo, $usuario = null, $activo = '', $clase_body = '')
{
    $GLOBALS['_usuario_plantilla'] = $usuario;
    $GLOBALS['_es_pagina_acceso'] = str_contains($clase_body, 'pagina-acceso');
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
    <link rel="icon" type="image/png" href="img/favicon.png">
    <link rel="apple-touch-icon" href="img/apple-touch-icon.png">
    <link rel="stylesheet" href="css/estilos.css?v=<?= (int)@filemtime(__DIR__ . '/public/css/estilos.css') ?>">
</head>
<body class="<?= e($clase_body) ?>" data-vista="<?= e(vista_actual_nombre()) ?>">
<?php iconos(); ?>
<?php if (!$GLOBALS['_es_pagina_acceso']): ?>
<nav class="barra no-imprimir">
    <div class="barra-interior">
        <a class="marca" href="<?= $usuario ? 'panel.php' : 'login.php' ?>">
            <?= logo_gassafe('icono') ?>
            <?= texto_marca_html() ?>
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
                    <button type="submit" class="enlace-boton boton-salir-menu">Salir</button>
                </form>
            </li>
        </ul>
        <?php endif; ?>
    </div>
</nav>
<?php endif; ?>
<main class="contenido">
<?php
    foreach (tomar_avisos() as $aviso) {
        echo '<p class="aviso aviso-' . e($aviso['tipo']) . '" role="status">' . e($aviso['texto']) . '</p>';
    }
}

// Renderiza el asistente interactivo en el margen inferior en todas las vistas
function asistente_global($usuario = null)
{
    $vista = vista_actual_nombre();
    if ($vista === 'etiqueta') {
        // En etiquetas se oculta al imprimir con .no-imprimir, pero sigue disponible en pantalla
    }
    $con_soporte = $usuario !== null && (int) SOPORTE_CHAT_ID !== 0;
    ?>
<button type="button" class="boton-michi no-imprimir" id="abrir-ayuda" aria-haspopup="dialog" aria-controls="ayuda" aria-expanded="false" aria-label="Michi, asistente de ayuda">
    <span class="michi-globo" id="michi-globo">¿Dudas aquí?</span>
    <span class="michi-figura" id="michi-figura" aria-hidden="true"></span>
</button>

<dialog class="ventana-ayuda no-imprimir" id="ayuda" data-vista="<?= e($vista) ?>" aria-labelledby="ayuda-titulo">
<div class="ventana-contenido">
    <div class="ventana-cabecera">
        <div class="michi-cabecera">
            <svg class="michi michi-interactivo" id="michi" viewBox="0 0 64 64" role="button" tabindex="0" aria-label="Acariciar asistente"></svg>
            <div>
                <h2 id="ayuda-titulo">Michi</h2>
                <p class="michi-subtitulo" id="michi-subtitulo">Guía de esta pantalla</p>
                <button type="button" class="enlace-boton cambiar-asistente" id="cambiar-asistente" aria-expanded="false" aria-controls="menu-asistentes">Cambiar compañero</button>
            </div>
        </div>
        <button type="button" class="boton-cerrar" id="cerrar-ayuda" aria-label="Cerrar ayuda">
            <svg class="icono" aria-hidden="true"><use href="#i-cerrar"></use></svg>
        </button>
    </div>

    <div class="menu-asistentes" id="menu-asistentes" hidden>
        <button type="button" class="asistente-opcion" data-nombre="Michi" data-emoji="🐱" data-sonido="¡Miau! Te explico cualquier dato de esta vista 🐾">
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
                <g class="asistente-patitas">
                    <ellipse class="michi-blanco pata-borde" cx="19" cy="58" rx="6.5" ry="4.5"/>
                    <ellipse class="michi-blanco pata-borde" cx="45" cy="58" rx="6.5" ry="4.5"/>
                    <path class="pata-dedos" d="M17 56.5v3M21 56.5v3M43 56.5v3M47 56.5v3"/>
                </g>
            </svg>
            <span>Michi</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Doggo" data-emoji="🐶" data-sonido="¡Guau! Olfateando que todo esté seguro 🐾">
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
                <g class="asistente-patitas">
                    <ellipse class="doggo-hocico pata-borde" cx="19" cy="58" rx="6.5" ry="4.5"/>
                    <ellipse class="doggo-hocico pata-borde" cx="45" cy="58" rx="6.5" ry="4.5"/>
                    <path class="pata-dedos" d="M17 56.5v3M21 56.5v3M43 56.5v3M47 56.5v3"/>
                </g>
            </svg>
            <span>Doggo</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Canario" data-emoji="🐤" data-sonido="¡Pío pío! Vigilando el aire contigo 🐤">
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
                <g class="asistente-patitas">
                    <path class="canario-patita" d="M21 56l-3 5M21 56v5M21 56l3 5M43 56l-3 5M43 56v5M43 56l3 5"/>
                </g>
            </svg>
            <span>Canario</span>
        </button>
        <button type="button" class="asistente-opcion" data-nombre="Rata" data-emoji="🐭" data-sonido="¡Chii! Atento a cualquier cambio en el aire 🐭">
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
                <g class="asistente-patitas">
                    <ellipse class="rata-oreja pata-borde" cx="19" cy="58" rx="6" ry="4"/>
                    <ellipse class="rata-oreja pata-borde" cx="45" cy="58" rx="6" ry="4"/>
                    <path class="pata-dedos" d="M17 56.5v3M21 56.5v3M43 56.5v3M47 56.5v3"/>
                </g>
            </svg>
            <span>Rata</span>
        </button>
    </div>

    <div id="ayuda-chat">
        <div class="chat" id="chat-mensajes" role="log" aria-live="polite"></div>
        <button type="button" class="enlace-boton chat-limpiar" id="limpiar-chat">Limpiar conversación</button>
        <?php if ($usuario !== null): ?>
        <form class="asistente-consulta-form" id="asistente-consulta-form" data-csrf="<?= e(token_csrf()) ?>">
            <div class="asistente-consulta-fila">
                <label for="asistente-consulta-texto" class="oculto">Pregúntale al asistente sobre tus equipos</label>
                <input id="asistente-consulta-texto" type="text" maxlength="500" placeholder="Ej.: últimos 5 reinicios del dispositivo…">
                <button type="submit" class="boton boton-chico boton-principal">Consultar</button>
            </div>
            <label class="casilla asistente-tg-casilla">
                <input type="checkbox" id="asistente-enviar-tg" value="1">
                <span>Enviar respuesta también a mi bot de Telegram</span>
            </label>
        </form>
        <?php endif; ?>
        <p class="chat-titulo-opciones">Preguntas frecuentes de esta vista:</p>
        <div class="chat-opciones" id="chat-opciones"></div>
        <div class="chat-acciones-pie">
            <button type="button" class="boton boton-chico chat-ver-mas" id="ver-mas">Guía rápida de seguridad</button>
            <?php if ($con_soporte): ?>
            <button type="button" class="boton boton-chico chat-ver-mas" id="abrir-soporte">Soporte en vivo</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($con_soporte): ?>
    <div id="ayuda-soporte" hidden>
        <button type="button" class="enlace-boton chat-volver" id="volver-soporte">&larr; Volver al asistente</button>
        <p class="ayuda">Escríbele al equipo de soporte de GasSafe y te responderemos aquí mismo. También puedes enviar <code>/estado</code>, <code>/resumen</code> o <code>/ayuda</code>.</p>
        <div class="chat" id="soporte-mensajes" role="log" aria-live="polite"></div>
        <form class="soporte-form" id="soporte-form">
            <?= campo_csrf() ?>
            <label for="soporte-texto" class="oculto">Mensaje para soporte</label>
            <textarea id="soporte-texto" name="texto" rows="2" maxlength="1000" required placeholder="Escribe tu consulta…"></textarea>
            <button type="submit" class="boton boton-chico boton-principal">Enviar</button>
        </form>
        <p class="ayuda soporte-error" id="soporte-error" role="alert"></p>
    </div>
    <?php endif; ?>

    <div id="ayuda-guia" hidden>
        <button type="button" class="enlace-boton chat-volver" id="volver-chat">&larr; Volver a las preguntas</button>
        <h3>Estados del detector GasSafe</h3>
        <dl class="ayuda-estados">
            <div><dt>🟢 Aire limpio (Normal)</dt><dd>El aire es seguro y el detector está enviando lecturas en tiempo real.</dd></div>
            <div><dt>🕒 Estabilizando sensor</dt><dd>Al encenderse, el detector calienta su sensor unos 2 minutos antes de activar alertas.</dd></div>
            <div><dt>🔴 ¡Fuga de gas detectada!</dt><dd>El gas superó el límite seguro. Suena la alarma en casa, se activan avisos familiares y aparecen botones directos a emergencias.</dd></div>
            <div><dt>🟠 Temperatura alta</dt><dd>La habitación superó los <?= (int) TEMP_ALERTA ?> °C aunque no haya gas.</dd></div>
            <div><dt>⚪ Sin conexión</dt><dd>El equipo lleva varios segundos sin reportar datos. Revisa enchufe y WiFi.</dd></div>
        </dl>

        <h3>Qué hacer ante olor o alerta de gas</h3>
        <ol class="ayuda-pasos">
            <li>Abre puertas y ventanas de inmediato para ventilar.</li>
            <li>No enciendas ni apagues luces, enchufes ni fósforos.</li>
            <li>Cierra la llave de paso del gas solo si es seguro acercarse.</li>
            <li>Sal al exterior y llama a <strong>Bomberos (132)</strong>.</li>
        </ol>
    </div>
</div>
</dialog>
    <?php
}

function pie($scripts = [])
{
    $usuario = $GLOBALS['_usuario_plantilla'] ?? null;
    $es_acceso = !empty($GLOBALS['_es_pagina_acceso']);
    ?>
</main>
<?php asistente_global($usuario); ?>
<?php if (!$es_acceso): ?>
<footer class="pie no-imprimir">
    <div class="pie-interior">
        <?= logo_gassafe('icono', 'pie-logo') ?>
        <p><strong><?= e(NOMBRE_SITIO) ?></strong> · Monitoreo inteligente de gas, temperatura y bienestar para tu hogar.</p>
    </div>
</footer>
<?php endif; ?>
<?php
    $todos = array_values(array_unique(array_merge($scripts, ['js/preguntas.js', 'js/ayuda.js', 'js/interacciones.js'])));
    foreach ($todos as $script):
?>
<script src="<?= e($script) ?>?v=<?= (int)@filemtime(__DIR__ . '/public/' . $script) ?>"></script>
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
    <symbol id="i-termometro" viewBox="0 0 24 24"><path d="M10 14.2V5a2 2 0 1 1 4 0v9.2a4.5 4.5 0 1 1-4 0z"/><circle cx="12" cy="17.5" r="1.6" fill="currentColor"/><path d="M12 8.5v7.5"/><path d="M16.5 6h2M16.5 9.5h1.5M16.5 13h2"/></symbol>
    <symbol id="i-gota" viewBox="0 0 24 24"><path d="M12 3.2C12 3.2 6 10.2 6 14.8a6 6 0 0 0 12 0C18 10.2 12 3.2 12 3.2z"/><path d="M9.5 15.5a2.8 2.8 0 0 0 2.5 2.5"/></symbol>
    <symbol id="i-wifi" viewBox="0 0 24 24"><path d="M2.5 9.5a15 15 0 0 1 19 0"/><path d="M6 13a10 10 0 0 1 12 0"/><path d="M9.5 16.5a5 5 0 0 1 5 0"/><circle cx="12" cy="19.8" r="1.2" fill="currentColor"/></symbol>
    <symbol id="i-escudo" viewBox="0 0 24 24"><path d="M12 2.8 4.5 6v5.8c0 5 3.2 8.7 7.5 10.4 4.3-1.7 7.5-5.4 7.5-10.4V6z"/><path d="m8.8 12.2 2.2 2.3 4.4-4.5"/></symbol>
    <symbol id="i-hogar" viewBox="0 0 24 24"><path d="M3 10.8 12 3.5l9 7.3"/><path d="M5.5 9.5V20h13V9.5"/><path d="M10 20v-5.5h4V20"/></symbol>
    <symbol id="i-ayuda" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 1 1 3.5 2.3c-.8.4-1.1.9-1.1 1.7"/><circle cx="12" cy="16.8" r="0.8" fill="currentColor"/></symbol>
    <symbol id="i-sin-senal" viewBox="0 0 24 24"><path d="M3 3l18 18"/><path d="M8.5 16.5a5 5 0 0 1 7 0"/><path d="M5 12.5a10 10 0 0 1 4-2.3"/><path d="M19 12.5a10 10 0 0 0-3.2-2"/><path d="M12 20h.01"/></symbol>
    <symbol id="i-reinicio" viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 2.4-5.7"/><path d="M4 4v4.5h4.5"/></symbol>
    <symbol id="i-cerrar" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></symbol>
    <symbol id="i-telefono" viewBox="0 0 24 24"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></symbol>
    <symbol id="i-llave" viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.7-8.7M16 7l2.5 2.5M18.5 4.5 21 7"/></symbol>
    <symbol id="i-huella" viewBox="0 0 24 24"><path d="M7.5 10.5a4.5 4.5 0 0 1 9 0v1.5c0 2.8-.6 5.2-1.8 7.5"/><path d="M12 10.5v2.5c0 2.5-.5 4.8-1.6 6.8"/><path d="M9.2 14.5c-.2 1.8-.8 3.4-1.7 4.8"/><path d="M5 12c0-3.9 3.1-7 7-7s7 3.1 7 7c0 1.9-.3 3.7-1 5.4"/><path d="M6.2 15.8A11 11 0 0 1 5 12"/></symbol>
    <symbol id="i-usuario" viewBox="0 0 24 24"><circle cx="12" cy="8.2" r="3.6"/><path d="M5 19.5c0-3.4 3.1-5.8 7-5.8s7 2.4 7 5.8"/></symbol>
    <symbol id="i-qr" viewBox="0 0 24 24"><rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1.2"/><rect x="14" y="3.5" width="6.5" height="6.5" rx="1.2"/><rect x="3.5" y="14" width="6.5" height="6.5" rx="1.2"/><path d="M14 14h2.5v2.5H14zM18 14h2.5v2.5H18zM14 18h2.5v2.5H14zM18 18h2.5v2.5H18z"/></symbol>
    <symbol id="i-flecha-izq" viewBox="0 0 24 24"><path d="M19 12H5"/><path d="m11 6-6 6 6 6"/></symbol>
    <symbol id="i-ojo" viewBox="0 0 24 24"><path d="M2.2 12S5.8 5.5 12 5.5 21.8 12 21.8 12 18.2 18.5 12 18.5 2.2 12 2.2 12z"/><circle cx="12" cy="12" r="3"/></symbol>
    <symbol id="i-ojo-off" viewBox="0 0 24 24"><path d="M3 3l18 18"/><path d="M10.6 6A9.8 9.8 0 0 1 12 5.5c6.2 0 9.8 6.5 9.8 6.5a16.8 16.8 0 0 1-3.4 4.2"/><path d="M6.2 6.8C3.8 8.6 2.2 12 2.2 12s3.6 6.5 9.8 6.5c1.5 0 2.9-.4 4.1-1"/></symbol>
    <symbol id="i-telegram" viewBox="0 0 24 24"><path d="M21.2 4.4 2.9 11.5c-.8.3-.8 1.4.1 1.7l4.6 1.5 1.8 5.4c.3.8 1.3 1 1.8.3l2.6-3.1 4.8 3.5c.7.5 1.7.1 1.9-.8l2.5-14.4c.2-.9-.7-1.6-1.8-1.2z"/><path d="m7.6 14.7 10.2-6.8"/></symbol>
</svg>
<?php
}
