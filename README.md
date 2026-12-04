# GasSafe — Plataforma IoT de Detección de Gas y Monitoreo del Hogar

<p align="center">
  <img src="servidor/public/img/logo-claro.png" alt="GasSafe" width="180">
</p>

**GasSafe** es una plataforma IoT completa diseñada para proteger hogares —con foco especial en adultos mayores que viven solos— mediante la detección temprana de fugas de gas y el monitoreo continuo de temperatura, humedad y conectividad.

- **Plataforma en producción:** [https://gassafe.duckdns.org](https://gassafe.duckdns.org)
- **Infraestructura:** AWS Lightsail (Ubuntu 24.04 LTS, Apache, PHP 8, MariaDB, EMQX) con cifrado **HTTPS (Let's Encrypt)**
- **Alcance de seguridad:** El dispositivo **detecta, emite alarma sonora local y notifica de inmediato** a la familia; no corta físicamente la llave de paso del gas.

---

## 1. Arquitectura General

```text
┌────────────────────────────────────┐
│  ESP32 (Hardware en el hogar)      │
│  • Sensor MQ-2 (gas, pin SP/36)    │
│  • Sensor DHT11 (clima, pin G4)    │
│  • Buzzer local (alarma, pin G19)  │
└─────────────────┬──────────────────┘
                  │ MQTT cada 2 s (autenticado por equipo)
                  ▼
┌─────────────────────────────────────────────────────────────────────────┐
│  Servidor AWS Lightsail — https://gassafe.duckdns.org                   │
│                                                                         │
│  EMQX ──webhook local──▶ ingest.php ──▶ MariaDB                         │
│                                           ▲   │                         │
│   ┌───────────────────────────────────────┘   ▼                         │
│   │  Plataforma Web (PHP 8 + JS nativo)     bot.php (alarma-gas-bot)    │
│   │  • Dashboard en vivo (2 s)              • Alertas por Telegram      │
│   │  • Login: Acceso rápido / Google / Mail • Llamadas Twilio Voice     │
│   │  • Asistente contextual + n8n_api.php   • Comandos y consultas NLP  │
│   └─────────────────────────────────────────┴───────────────────────────┘
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 2. Funcionalidades Implementadas (Estado en Producción)

### Hardware y Firmware (`esp32/alarma_gas/`)
- **Detección calibrada de gas (MQ-2):** umbral calibrado con mediciones reales en **`700`** (aire limpio `100–400`, gas butano `900–2000` en escala `0–4095`), **histéresis de `150`** (normaliza bajo `550`) y período de estabilización inicial de **120 s** sin falsas alarmas. Informe completo en [`docs/calibracion-umbral.md`](docs/calibracion-umbral.md).
- **Alarma sonora local independiente de internet (Buzzer en `G19`):** ráfagas rápidas de alta resonancia ante fuga de gas + tono breve de confirmación al cumplirse 1 minuto de normalización. Soporta buzzer pasivo (PWM) y activo.
- **Clima ambiental (DHT11 en `G4`):** temperatura (°C) y humedad relativa (%) enviadas cada **2 segundos**.

### Plataforma Web GasSafe (`servidor/public/`)
- **Identidad visual y diseño 100 % responsivo:** logos de marca GasSafe adaptados automáticamente a modo claro y modo oscuro (`favicon`, `apple-touch-icon`, barra de navegación, pantallas de acceso y etiquetas QR), con soporte verificado para móviles (`393×852`) y escritorio.
- **Dashboard en tiempo real pensado para todas las edades:**
  - **Medidor de aguja SVG** con zonas claras (`Limpio`, `Alerta`, `Máx.`) y estado principal legible (`SEGURO`, `ATENCIÓN`, `¡PELIGRO!`).
  - **Tarjetas visuales de Temperatura y Humedad** con íconos dedicados, clasificación humana (`Fresco`, `Agradable`, `Cálido`, `¡Calor alto!` desde 40 °C; `Seco`, `Ideal`, `Húmedo`) y barras de confort.
  - **Gráficos interactivos (Chart.js):** áreas degradadas, resúmenes superiores (`Actual`, `Mínima`, `Máxima` / `Sin fugas`, `Máximo`, `Límite alerta`) y selector de rangos (`15 min`, `1 hora`, `6 horas`, `24 horas`).
  - **Botones de emergencia directos en alerta:** acceso inmediato a **Bomberos (132)**, teléfono de la persona que vive en casa y **SAMU (131)**.
  - **Micro-interacciones y animaciones (`js/interacciones.js`):** entrada escalonada, elevación y zoom al pasar el cursor, efecto *spotlight*, conteo suave de valores, pulso radar de estado en línea y tarjetas clicables que llevan y resaltan su gráfico o tabla.
- **Gestión de hogares, familia y activación por QR:**
  - Múltiples hogares por cuenta, roles **Titular** y **Familiar**, vinculación escaneando el código QR de la caja (`vincular.php`), familiares que se unen escaneando el mismo QR con aprobación del titular (hasta 6 personas por hogar, contando al titular), liberación/desvinculación de equipos y generación de etiquetas imprimibles (`etiqueta.php`).

### Autenticación, Cuentas y Seguridad
- **Login profesional multi-método (`login.php` y `registro.php`):**
  1. **Acceso rápido biométrico (WebAuthn / Passkeys):** implementación nativa en PHP + OpenSSL (`ES256` / `RS256`, compatible con Touch ID, Face ID y Windows Hello) con **límite de hasta 3 dispositivos por cuenta** (`MAX_PASSKEYS_USUARIO = 3`).
  2. **Continuar con Google (OAuth 2.0 / OpenID Connect):** inicio de sesión y creación automática de cuenta con Gmail (`google_auth.php`), publicado en producción en Google Cloud Console.
  3. **Correo electrónico y contraseña:** formulario clásico con protección contra fuerza bruta (`intentos_login`) y hashes `password_hash()`.
  4. **Activación con código de caja:** entrada directa con código de 8 caracteres (`AB12-CD34`).
- **Sesiones persistentes seguras (30 días):** cookie `HttpOnly` + `Secure` + `SameSite=Lax` basada en token dividido `selector:validador` (solo se almacena `SHA-256` en MariaDB) con rotación automática en cada restauración.
- **Cifrado HTTPS (TLS):** dominio gratuito **`https://gassafe.duckdns.org`** (DuckDNS) con certificado Let's Encrypt, redirección automática HTTP→HTTPS, renovación cada 90 días y cabecera `Strict-Transport-Security`.
- **Seguridad adicional:** protección CSRF en todos los formularios/endpoints, claves MQTT únicas por equipo (`emqx_auth.php`), aislamiento de tópicos por dispositivo (`emqx_acl.php`) y endurecimiento de auditoría (PR #1 / `bd9b507`: códigos de vinculación, flujo Google OAuth, cola de avisos y limpieza automática).

### Alertas Multicanal, Asistente Interactivo y n8n
- **Llamadas telefónicas reales de emergencia (Twilio Programmable Voice):** ante detección de gas, llama al celular del usuario y lee en español la ubicación del hogar/detector, el nivel de gas, la temperatura e instrucciones de seguridad (incluye respaldo gratuito con CallMeBot y botón **Probar la llamada** en Perfil).
- **Bot de Telegram (`servidor/bot.php`):** alertas instantáneas de fuga, normalización, cortes de conexión (5 min), reinicios y resumen diario configurable a la hora elegida.
- **Asistente contextual en todas las vistas:** 4 compañeros seleccionables (**Michi**, **Doggo**, **Canario**, **Rata**) apoyados en el margen inferior, con seguimiento de mirada, reacciones ante alertas, guía contextual según la pantalla actual y botones `¿Qué es?` / `Explicar datos` en vivo.
- **Asistente Web ↔ Telegram ↔ n8n (`servidor/asistente.php`, `asistente_api.php`, `n8n_api.php`):**
  - Permite consultar registros reales tanto en el chat web (con opción de reenviar el reporte al bot de Telegram) como escribiendo directo en Telegram mediante comandos (`/estado`, `/reinicios 5`, `/alertas 5`, `/cortes 5`, `/eventos 5`, `/lecturas 5`, `/resumen`) o en lenguaje natural (ej. *«Dame los últimos 5 registros de reinicio del dispositivo»*).
  - Incluye API JSON autenticada por `X-Api-Key` (`n8n_api.php`), soporte de webhook saliente (`N8N_WEBHOOK_URL`) y flujo importable en [`herramientas/n8n_workflow_gassafe_telegram.json`](herramientas/n8n_workflow_gassafe_telegram.json).

---

### Cuidado familiar compartido (P16)
- **Persona cuidada sin cuenta propia:** cada hogar tiene un perfil (`persona.php`) con foto, contacto, movilidad, información clave y notas de emergencia, alergias y medicamentos. Lo ven todos los miembros; solo el titular lo edita y decide si los familiares ven alergias y medicamentos.
- **Invitaciones familiares por QR** (`invitacion.php`), independientes del QR de los detectores: token aleatorio de 256 bits (la base guarda solo su SHA-256), una persona por invitación, vencen en 7 días y el titular puede anularlas. También se puede invitar al correo de una cuenta existente, que la acepta o rechaza desde su panel.
- **Dos formas de sumar familiares, un solo límite:** invitación del titular (QR familiar o correo) o **solicitud** escaneando el QR de un detector, que el titular aprueba. Máximo `MAX_MIEMBROS_HOGAR` = 6 personas contando al titular (titular + 5 familiares); las invitaciones pendientes reservan lugar (se vuelve a comprobar al aceptar o aprobar, con el hogar bloqueado) y las solicitudes no, para que nadie con el código de la caja pueda llenar el hogar.
- **Bitácora familiar:** visitas, observaciones y novedades que registra cualquier miembro.
- **Registro de actividad** (`registro_actividad`): invitaciones, altas, salidas, ediciones, fotos y equipos; el titular lo ve en "Actividad reciente". Nunca guarda datos médicos.
- **Fotos de perfil** (persona cuidada y familiares): se valida el contenido real, se reducen a 400×400 JPEG sin EXIF (sin GPS), se guardan fuera de `public/` en `/var/lib/alarma-gas/fotos` y solo se entregan por `foto.php` a miembros del mismo hogar.
- **Alertas:** la alerta de gas identifica a la persona en casa e incluye su movilidad e información clave. Alergias, medicamentos y notas nunca salen de la plataforma, y la llamada telefónica no lleva datos de la persona (en Twilio Trial el guion viaja por Twimlets).
- **Página del hogar en secciones:** Información del hogar, Persona cuidada, Familiares vinculados, Invitaciones QR, Equipos detectores y Configuración.

| Acción | Titular | Familiar |
|---|---|---|
| Ver estado, persona cuidada y bitácora; recibir alertas | Sí | Sí |
| Ver alergias y medicamentos | Sí | Si el titular lo permite |
| Escribir en la bitácora | Sí | Sí (borra solo lo suyo) |
| Editar persona cuidada, hogar y equipos | Sí | No |
| Invitar, anular invitaciones y quitar familiares | Sí | No |
| Ver la actividad del hogar | Sí | No |

---

## 3. Stack Tecnológico

| Capa | Tecnologías |
|---|---|
| **Hardware / IoT** | ESP32, sensor de gas MQ-2, sensor de temperatura/humedad DHT11, Buzzer en `G19`, Arduino C++ (`PubSubClient`, `DHT`) |
| **Mensajería IoT** | MQTT sobre broker **EMQX** con autenticación HTTP y ACL por equipo |
| **Backend** | **PHP 8+** puro (sin Composer ni frameworks externos), OpenSSL (WebAuthn), cURL/streams nativos |
| **Base de Datos** | **MariaDB / MySQL** (`utf8mb4`, consultas preparadas `mysqli`) |
| **Frontend** | HTML5 semántico, CSS3 moderno (modo claro/oscuro), JavaScript Vanilla, Chart.js 4.6.1, qrcode-generator 2.0.4, tipografía Atkinson Hyperlegible Next |
| **Autenticación** | WebAuthn Passkeys (`ES256`/`RS256`), Google OAuth 2.0 / OIDC, sesiones PHP + cookies persistentes rotativas |
| **Notificaciones y Automatización** | Telegram Bot API, **Twilio Programmable Voice**, CallMeBot (respaldo), **n8n** (webhook + API JSON) |
| **Infraestructura** | AWS Lightsail (Ubuntu 24.04), Apache 2, DuckDNS (`gassafe.duckdns.org`), Certbot / Let's Encrypt |

---

## 4. Estructura del Repositorio

```text
alarma-gas/
├── README.md
├── docs/
│   └── calibracion-umbral.md                 # Mediciones reales y justificación del umbral MQ-2 (700/150)
├── esp32/alarma_gas/
│   ├── alarma_gas.ino                        # Firmware ESP32 (MQ-2, DHT11, Buzzer G19, MQTT)
│   └── config.ejemplo.h                      # Plantilla de WiFi, MQTT, pines y calibración (config.h ignorado)
├── herramientas/
│   ├── n8n_workflow_gassafe_telegram.json    # Flujo importable para n8n (Asistente + Telegram)
│   ├── probar_llamada_twilio.php             # Script CLI para pruebas de llamadas Twilio Voice
│   └── simular_esp32.py                      # Simulador MQTT de la placa ESP32
└── servidor/
    ├── instalar.sh                           # Instalación completa desde cero en Lightsail Ubuntu
    ├── actualizar.sh                         # Despliegue: git pull + migrar.php + reinicio de bot
    ├── https.sh                              # Activación automática de HTTPS con DuckDNS + Let's Encrypt
    ├── telegram.sh                           # Configuración del bot de Telegram y servicio systemd
    ├── twilio.sh                             # Configuración de credenciales Twilio Voice
    ├── base_datos.sql                        # Esquema completo de MariaDB (usuarios, hogares, equipos, lecturas, eventos, notificaciones, soporte, sesiones_recordadas, passkeys)
    ├── migrar.php                            # Aplica cambios incrementales de base_datos.sql
    ├── crear_admin.php                       # Crea o promueve una cuenta administradora
    ├── config.ejemplo.php                    # Plantilla de configuración (config.php ignorado en Git)
    ├── funciones.php                         # BD, constantes, utilidades y validaciones
    ├── sesion.php                            # Sesiones, CSRF, cookies de 30 días, rate-limiting
    ├── plantilla.php                         # Layout global, marca GasSafe, íconos y asistente global
    ├── equipos.php                           # Cálculo de estados de dispositivos y hogares
    ├── passkeys.php                          # Criptografía WebAuthn (ES256/RS256, límite 3 dispositivos)
    ├── avisos.php                            # Telegram, Twilio Voice, CallMeBot y resúmenes
    ├── asistente.php                         # Motor compartido de consultas (Web, Telegram y n8n)
    ├── bot.php                               # Demonio systemd (alarma-gas-bot)
    ├── familia.php                           # P16: invitaciones, persona cuidada, bitácora y registro de actividad
    ├── fotos.php                             # P16: validación, limpieza EXIF y guardado de fotos
    └── public/                               # DocumentRoot público de Apache
        ├── login.php, registro.php, salir.php, google_auth.php, passkey.php
        ├── panel.php, hogar.php, vincular.php, dispositivo.php, perfil.php
        ├── persona.php, invitacion.php, foto.php  # P16: persona cuidada, invitaciones familiares y fotos protegidas
        ├── admin.php, etiqueta.php
        ├── api.php, asistente_api.php, soporte.php, n8n_api.php
        ├── ingest.php, emqx_auth.php, emqx_acl.php
        ├── css/estilos.css
        ├── img/                              # Logos GasSafe (claro/oscuro, isotipos, favicon, apple-touch-icon)
        ├── js/                               # dashboard.js, panel.js, ayuda.js, preguntas.js, passkey.js, interacciones.js, qr.js, vincular.js, etiqueta.js
        └── vendor/                           # Chart.js, qrcode.js y fuente Atkinson Hyperlegible Next
```

> Los archivos con credenciales reales (`servidor/config.php` y `esp32/alarma_gas/config.h`) están protegidos en `.gitignore` y nunca se suben al repositorio.

---

## 5. Conexiones de Hardware (ESP32)

| Componente | Pin ESP32 | Alimentación / Notas |
|---|---|---|
| **MQ-2** (salida analógica `AO`) | `SP` (`GPIO36`) | `3V3` (o `5V` con divisor de voltaje; usar solo pines ADC1: `SP`, `SN`, `G32–G35`) |
| **DHT11** (señal `OUT`) | `G4` (`GPIO4`) | `3V3` |
| **Buzzer** (alarma local) | `G19` (`GPIO19`) + `GND` | Configurable como pasivo (PWM) o activo en `config.h` |

---

## 6. Despliegue y Operación en Producción

### Actualizar la instancia Lightsail tras cambios en `main`
```bash
ssh emqx
cd /var/www/alarma-gas
bash servidor/actualizar.sh
```

### Pasos únicos para activar P16 en una instancia existente
`actualizar.sh` aplica el código y las tablas nuevas (solo se agregan; no se modifica ni borra nada existente). Para las fotos hace falta además, una sola vez:
```bash
sudo apt install php-gd
sudo install -d -o www-data -g www-data -m 750 /var/lib/alarma-gas/fotos
printf 'upload_max_filesize = 8M\npost_max_size = 10M\n' | sudo tee /etc/php/*/apache2/conf.d/99-alarma-gas.ini
sudo systemctl restart apache2
```
Sin estos pasos todo funciona igual, pero no aparece la opción de subir fotos. Las instalaciones nuevas con `instalar.sh` ya lo hacen.

### Scripts de configuración en la instancia
- **Instalación inicial:** `sudo bash servidor/instalar.sh`
- **Crear administrador:** `php servidor/crear_admin.php tu@correo.cl`
- **Activar dominio gratuito DuckDNS + HTTPS:** `sudo bash servidor/https.sh gassafe.duckdns.org tu@correo.cl`
- **Configurar Bot de Telegram:** `sudo bash servidor/telegram.sh TOKEN_DE_BOTFATHER`
- **Configurar llamadas Twilio Voice:** `sudo bash servidor/twilio.sh`
- **Ver logs del bot:** `sudo journalctl -u alarma-gas-bot -f`
- **Ver logs de Apache:** `sudo tail -n 50 /var/log/apache2/alarma-gas-error.log`

### Configuración de Google OAuth 2.0 (en `servidor/config.php`)
En Google Cloud Console (*Google Auth Platform → Clientes OAuth 2.0*), configurar como URI de redirección autorizada `https://gassafe.duckdns.org/google_auth.php` y definir en `servidor/config.php`:
```php
define('GOOGLE_CLIENT_ID', 'TU_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'GOCSPX-TU_SECRET');
```

### Pruebas locales sin hardware físico
```bash
# Simular placa ESP32 por MQTT
python3 -m venv ~/.venvs/alarma-gas
~/.venvs/alarma-gas/bin/pip install paho-mqtt
~/.venvs/alarma-gas/bin/python herramientas/simular_esp32.py --usuario tester --clave 'CLAVE_DE_TESTER'

# Probar llamada de emergencia Twilio Voice
php herramientas/probar_llamada_twilio.php +569XXXXXXXX
```

---

## 7. Estado del Proyecto y Roadmap (Trello `RJP- GasSafe`)

### Completado y validado
- `[P1]` Avisos por Telegram, llamadas de emergencia reales con Twilio Voice y validación en EMQX.
- `[P2]` Calibración del sensor MQ-2 con mediciones reales (`700/150`).
- `[P5]` Alarma sonora local (Buzzer en `G19`).
- `[P8 - parcial]` Dominio gratuito `https://gassafe.duckdns.org` con certificado HTTPS Let's Encrypt y puerto `443` activo.
- `[P10]` Rediseño visual GasSafe, responsividad móvil, medidor/gráficos claros y animaciones interactivas.
- `[P11]` Acceso rápido (Passkeys con límite de 3 dispositivos), cookies persistentes de 30 días y Google OAuth 2.0.
- `[P12]` Asistente contextual en todas las vistas conectado con Telegram y n8n.
- `[P14]` Creación automática de cuentas GasSafe con Google.
- `[T1–T4]` Pruebas QA de funcionamiento normal, detección de gas, pérdida de WiFi y corte de energía.

### Próximos pasos (Backlog)
- `[P3]` Portal cautivo WiFi en ESP32 (configuración de WiFi sin editar código).
- `[P4]` Flujo unificado de alta de nuevas placas.
- `[P6]` Carcasa ventilada para cocina (en progreso).
- `[P7]` Respaldo de energía con batería.
- `[P8 - pendiente]` Cifrado MQTT TLS (`8883`) en EMQX y certificados en firmware ESP32.
- `[P9]` LEDs referenciales de umbral en el prototipo físico.
- `[P13]` Versionado automático de caché (`?v=`) para CSS y JS en `plantilla.php`.
- `[P15]` Permitir vinculación/compartición de un mismo dispositivo GasSafe con diferentes cuentas.
- `[P16]` Perfiles diferenciados e invitaciones familiares por QR: **implementado en la rama `p16-perfiles-familia`**, pendiente de revisión y despliegue.

---

## Equipo

- **Richard Mansilla**
- **Jorge Mendoza**
- **Pedro Huaiquiche**
- **Cristian Oyarzún**

---

## Licencias de terceros

- **Chart.js 4.6.1** — licencia MIT (`servidor/public/vendor/LICENSE-chartjs.md`)
- **qrcode-generator 2.0.4** (Kazuhiko Arase) — licencia MIT (`servidor/public/vendor/LICENSE-qrcode.txt`)
- **Atkinson Hyperlegible Next** — SIL Open Font License (`servidor/public/vendor/fonts/OFL.txt`)
