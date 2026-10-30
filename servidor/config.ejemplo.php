<?php
// =====================================================================
//  Plantilla de configuración del servidor.
//  En la instancia, instalar.sh crea config.php automáticamente con claves
//  generadas. Para trabajar en tu Mac, cópiala como config.php y complétala.
//  config.php está en .gitignore: nunca se sube a GitHub.
// =====================================================================

// Base de datos (MariaDB / MySQL)
define('DB_HOST', 'localhost');
define('DB_USUARIO', 'alarma_app');
define('DB_CLAVE', 'CAMBIA_ESTO');
define('DB_NOMBRE', 'alarma_gas');

// Clave que EMQX envía en la cabecera X-Token del webhook
define('WEBHOOK_TOKEN', 'CAMBIA_ESTO');

// Ajustes del dashboard
define('NOMBRE_LUGAR', 'Cocina');                 // aparece como título del dashboard
define('DISPOSITIVO_POR_DEFECTO', 'esp32-01');    // si aún no llegan datos
define('SEGUNDOS_SIN_DATOS', 10);                 // pasado este tiempo el equipo se marca sin conexión
define('TEMP_ALERTA', 50);                        // °C: sobre este valor el dashboard avisa calor alto
