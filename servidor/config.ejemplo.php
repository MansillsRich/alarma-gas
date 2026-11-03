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

// Clave que EMQX envía en la cabecera X-Token (webhook y autenticación de equipos)
define('WEBHOOK_TOKEN', 'CAMBIA_ESTO');

// Ajustes de la plataforma (si faltan, funciones.php usa estos mismos valores)
define('NOMBRE_SITIO', 'Alarma de Gas');
define('SEGUNDOS_SIN_DATOS', 10);     // pasado este tiempo el equipo se marca sin conexión
define('TEMP_ALERTA', 40);            // °C: sobre este valor el dashboard avisa calor alto (el DHT11 mide hasta 50 °C)
define('REGISTRO_ABIERTO', true);     // false: solo el administrador crea cuentas
define('ZONA_HORARIA', 'America/Santiago');  // hora de Chile en las fechas que muestra el servidor
