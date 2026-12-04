# GasSafe — Plataforma IoT de Detección de Gas y Monitoreo del Hogar

<p align="center">
  <img src="servidor/public/img/logo-claro.png" alt="GasSafe" width="180">
</p>

**GasSafe** es una plataforma IoT completa diseñada para proteger hogares —con foco especial en adultos mayores que viven solos— mediante la detección temprana de fugas de gas y el monitoreo continuo de temperatura, humedad y conectividad.

- **Plataforma en producción:** [https://gassafe.duckdns.org](https://gassafe.duckdns.org)
- **Tablero Trello y pruebas:** [RJP- GasSafe](https://trello.com/b/gCvgNjiK/rjp-gassafe)
- **Firmware ESP32:** [esp32/alarma_gas/alarma_gas.ino](esp32/alarma_gas/alarma_gas.ino)
- **Plataforma web:** [servidor/](servidor/)
- **Informe de calibración:** [docs/calibracion-umbral.md](docs/calibracion-umbral.md)
- **Pruebas funcionales:** [docs/pruebas-funcionales.md](docs/pruebas-funcionales.md)
- **Presentación EV3:** [docs/presentacion-ev3.pptx](docs/presentacion-ev3.pptx)
- **Informe técnico EV3:** [Informe - Detector de gas con monitoreo remoto (E3, 4 dic) (1).pdf](docs/Informe%20-%20Detector%20de%20gas%20con%20monitoreo%20remoto%20%28E3,%204%20dic%29%20%281%29.pdf)
- **Diagrama de circuito:** [docs/diagrama-circuito.jpg](docs/diagrama-circuito.jpg)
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
  - Múltiples hogares por cuenta, roles **Titular** y **Familiar**, vinculación escaneando el código QR de la caja (`vincular.php`), familiares que se unen escaneando el mismo QR con aprobación del titular (hasta 6 personas por hogar), liberación/desvinculación de equipos y generación de etiquetas imprimibles (`etiqueta.php`).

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
│   ├── Informe - Detector de gas con monitoreo remoto (E3, 4 dic) (1).pdf  # Informe técnico final EV3
│   ├── calibracion-umbral.md                 # Mediciones reales y justificación del umbral MQ-2 (700/150)
│   ├── diagrama-circuito.jpg                 # Diagrama de circuito final (montaje directo sin protoboard)
│   ├── diagrama-conexiones.svg               # Diagrama esquemático SVG del prototipo ESP32
│   ├── instalacion-esp32.md                  # Guía paso a paso de entorno Arduino IDE, armado y carga
│   ├── presentacion-ev3.pptx                 # Presentación de evaluación EV3 (UCT)
│   └── pruebas-funcionales.md                # Casos T1–T4, T8 y trazabilidad de calibración [P2]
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
    └── public/                               # DocumentRoot público de Apache
        ├── login.php, registro.php, salir.php, google_auth.php, passkey.php
        ├── panel.php, hogar.php, vincular.php, dispositivo.php, perfil.php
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

![Diagrama de circuito final — Prototipo GasSafe (ESP32, montaje directo sin protoboard)](docs/diagrama-circuito.jpg)

| Componente | Conexiones / Pines ESP32 | Alimentación y notas técnicas |
|---|---|---|
| **ESP32 DevKit (38 pines)** | Entrada **micro USB 5 V**; salida `3V3` (derivación directa) y pines `GND` dedicados | Recomendado cargador **5 V / 2 A** con cable USB corto (evita reinicios por *brownout*); el regulador interno entrega **3,3 V**. |
| **Sensor MQ-2** (gas/humo) | `AO` → **`SP` (`GPIO36`)**, `VCC` → `3V3` (derivación directa), `GND` → `GND` | Usa canal **ADC1** compatible con WiFi activo; alimentado a `3,3 V` sin divisor de voltaje; pin `DO` sin conexión. |
| **Sensor DHT11** (clima) | `out` → **`G4` (`GPIO4`)**, `+` → `3V3` (derivación directa), `-` → `GND` | Lectura de temperatura (°C) y humedad relativa (%) cada 2 s. |
| **Buzzer** (alarma local) | `+` → **`G19` (`GPIO19`)**, `-` → `GND` (junto a `G19`) | Configurable como pasivo (PWM, por defecto) o activo en `config.h`; alarma sonora local independiente de internet. |
| **Cables puente (sin protoboard)** | Derivación directa de `3V3` y conexiones directas a `GND` y GPIOs | Montaje directo sin protoboard para mayor firmeza mecánica en el prototipo final. |

---

## 6. Configuración y Carga del Firmware ESP32

Para instrucciones ampliadas, armado físico y diagnóstico de reinicios, consulta la guía detallada en [`docs/instalacion-esp32.md`](docs/instalacion-esp32.md).

### Requisitos de software
- **Arduino IDE 2.x+**
- **Paquete de placas:** `esp32` (*Espressif Systems*) instalado desde el *Gestor de placas*
- **Bibliotecas** (desde *Administrador de bibliotecas*):
  - `PubSubClient` (*Nick O'Leary*)
  - `DHT sensor library` (*Adafruit*)
  - `Adafruit Unified Sensor` (*Adafruit*)

### Pasos de configuración y ejecución
1. **Clonar el repositorio:**
   ```bash
   git clone https://github.com/MansillsRich/alarma-gas.git
   cd alarma-gas
   ```
2. **Crear el archivo de configuración local:** copia [`esp32/alarma_gas/config.ejemplo.h`](esp32/alarma_gas/config.ejemplo.h) como `esp32/alarma_gas/config.h` (ignorado en Git).
3. **Completar credenciales y red en `config.h`:**
   - `WIFI_SSID` y `WIFI_PASSWORD`: red WiFi de **2,4 GHz** (si usas el hotspot de un iPhone, activa **Maximizar compatibilidad** en *Compartir Internet*).
   - `MQTT_HOST`, `ID_EQUIPO` y `MQTT_CLAVE`: datos del servidor EMQX y credenciales del equipo registradas en el panel de administración.
4. **Confirmar parámetros de calibración por defecto:**
   - `GAS_UMBRAL 700`
   - `GAS_HISTERESIS 150` (normaliza bajo `550`)
   - `MQ2_CALENTAMIENTO_S 120`
5. **Compilar y subir desde Arduino IDE:**
   - Abre [`esp32/alarma_gas/alarma_gas.ino`](esp32/alarma_gas/alarma_gas.ino).
   - Selecciona la placa **ESP32 Dev Module** y el puerto serie correspondiente.
   - Haz clic en **Subir** (*Upload*).
6. **Verificar en Monitor Serie (`115200` baudios):**
   - Doble pitido inicial del buzzer en `G19` confirmando respuesta sonora.
   - Impresión del motivo de reinicio (`esp_reset_reason()`, p. ej. `ENCENDIDO`).
   - Mensaje de calentamiento del sensor MQ-2 durante **120 s**.
   - Publicación JSON cada **2 s** al tópico `alarma-gas/<ID_EQUIPO>/telemetria` (y envío inmediato ante cambios de estado).

---

## 7. Despliegue y Operación en Producción

### Actualizar la instancia Lightsail tras cambios en `main`
```bash
ssh emqx
cd /var/www/alarma-gas
bash servidor/actualizar.sh
```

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

## 8. Pruebas y Estado del Proyecto (Trello [`RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe))

### Resumen de pruebas funcionales verificadas
Detalle completo en [`docs/pruebas-funcionales.md`](docs/pruebas-funcionales.md) y evidencias en el tablero [RJP- GasSafe](https://trello.com/b/gCvgNjiK/rjp-gassafe).

| ID | Prueba | Escenario evaluado | Resultado |
|---|---|---|---|
| **T1** | Funcionamiento normal | Operación continua en aire limpio tras calentamiento de 120 s | **Verificada** — Lecturas estables (`100–400`), telemetría cada 2 s y sin falsas alarmas. |
| **T2** | Detección de gas | Exposición a gas butano a ~20 cm y posterior ventilación | **Verificada** — Alarma sonora local en `G19`, alerta en dashboard/Telegram/Twilio y normalización automática bajo `550`. |
| **T3** | Pérdida de WiFi | Desconexión temporal de la red WiFi durante operación | **Verificada** — Detección y buzzer local siguen activos (tareas FreeRTOS independientes); reconexión automática al volver la red. |
| **T4** | Corte de energía | Desconexión y reconexión eléctrica de la placa ESP32 | **Verificada** — Rearranque limpio, doble pitido inicial, registro de `esp_reset_reason()` y reconexión automática a WiFi/MQTT. |

> **Trazabilidad de calibración:** Hallazgo inicial (`GAS_UMBRAL 1800` demasiado alto para detectar una fuga a 20 cm) → mejora **`[P2]`** ([`docs/calibracion-umbral.md`](docs/calibracion-umbral.md): umbral calibrado en `700` / histéresis `150`) → repetición verificada en **`[T2]`**.

### Completado y validado
- `[P1]` Avisos por Telegram, llamadas de emergencia reales con Twilio Voice y validación en EMQX.
- `[P2]` Calibración del sensor MQ-2 con mediciones reales (`700/150`).
- `[P5]` Alarma sonora local (Buzzer en `G19`).
- `[P8 - parcial]` Dominio gratuito `https://gassafe.duckdns.org` con certificado HTTPS Let's Encrypt y puerto `443` activo.
- `[P10]` Rediseño visual GasSafe, responsividad móvil, medidor/gráficos claros y animaciones interactivas.
- `[P11]` Acceso rápido (Passkeys con límite de 3 dispositivos), cookies persistentes de 30 días y Google OAuth 2.0.
- `[P12]` Asistente contextual en todas las vistas conectado con Telegram y n8n.
- `[P13]` Versionado automático de caché (`?v=`) para CSS y JS en `plantilla.php`.
- `[P14]` Creación automática de cuentas GasSafe con Google.
- `[P15]` Hogar compartido (hasta 6 personas por hogar) y unión de familiares escaneando el código QR con aprobación del titular.
- Medidor numérico con escala visible en el dashboard en vivo.
- Registro de motivo de reinicio (`esp_reset_reason()`) en Monitor Serie y telemetría MQTT.
- `[T1–T4]` Pruebas QA de funcionamiento normal, detección de gas, pérdida de WiFi y corte de energía (más `[T8]` de hogar compartido).

### Próximos pasos (Backlog)
- `[P3]` Portal cautivo WiFi en ESP32 (configuración de WiFi sin editar código).
- `[P4]` Flujo unificado de alta de nuevas placas.
- `[P6]` Carcasa ventilada para cocina (en progreso).
- `[P7]` Respaldo de energía con batería.
- `[P8 - pendiente]` Cifrado MQTT TLS (`8883`) en EMQX y certificados en firmware ESP32.
- `[P9]` LEDs referenciales de umbral en el prototipo físico.
- `[P16]` Perfiles diferenciados: **Persona cuidada (adulto mayor)** y **Cuidador** (con foto de perfil, dirección y notas de emergencia).

---

## Equipo

- **Richard Mansilla**
- **Jorge Mendoza**
- **Pedro Huaiquiche**

---

## Licencias de terceros

- **Chart.js 4.6.1** — licencia MIT (`servidor/public/vendor/LICENSE-chartjs.md`)
- **qrcode-generator 2.0.4** (Kazuhiko Arase) — licencia MIT (`servidor/public/vendor/LICENSE-qrcode.txt`)
- **Atkinson Hyperlegible Next** — SIL Open Font License (`servidor/public/vendor/fonts/OFL.txt`)
