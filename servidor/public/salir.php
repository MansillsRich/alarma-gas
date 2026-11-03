<?php
// Cierra la sesión (solo por POST con token CSRF, para que un enlace ajeno no te desconecte)
require_once __DIR__ . '/../sesion.php';

if (!es_post()) {
    redirigir('panel.php');
}
verificar_csrf();
cerrar_sesion();
iniciar_sesion();
avisar('exito', 'Cerraste sesión.');
redirigir('login.php');
