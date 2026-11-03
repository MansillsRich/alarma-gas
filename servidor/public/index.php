<?php
// Entrada del sitio: a "Mis hogares" si hay sesión, si no al inicio de sesión.
require_once __DIR__ . '/../sesion.php';

redirigir(usuario_actual() ? 'panel.php' : 'login.php');
