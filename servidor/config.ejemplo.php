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

// Avisos por Telegram y llamadas (los completa servidor/telegram.sh; sin ellos no hay avisos)
// define('TELEGRAM_TOKEN', '123456789:AAH...');   // token de @BotFather: nunca lo subas a GitHub
// define('TELEGRAM_BOT', 'NombreDelBot');          // usuario del bot, sin @
// define('URL_PUBLICA', 'https://tu-nombre.duckdns.org');  // para los enlaces de mensajes y etiquetas QR
// define('MINUTOS_DESCONEXION', 5);                // sin datos por este tiempo -> aviso de equipo sin conexión
// define('CALLMEBOT_VOZ', 'es-US-Standard-A');     // voz de respaldo en CallMeBot si no hay Twilio
// define('SOPORTE_CHAT_ID', -1001234567890);      // chat (grupo o persona) que atiende el soporte en vivo

// Llamadas telefónicas reales con Twilio Programmable Voice (si faltan, se usa CallMeBot como respaldo)
// define('TWILIO_SID', 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');  // Account SID: nunca lo subas a GitHub
// define('TWILIO_TOKEN', 'tu_auth_token');                     // Auth Token: nunca lo subas a GitHub
// define('TWILIO_DESDE', '+15551234567');                      // número Twilio con capacidad de voz (E.164)
// define('TWILIO_VOZ', 'Polly.Mia');                           // voz en español para <Say>
// define('TWILIO_IDIOMA', 'es-MX');                            // idioma para <Say>
// define('TWILIO_API', 'https://api.twilio.com/2010-04-01');
