# Guía de Instalación, Armado y Carga del Firmware ESP32 — GasSafe

Esta guía permite preparar desde cero el prototipo físico de **GasSafe** (versión evaluada E3), armar el circuito electrónico, configurar las credenciales locales, cargar el firmware en la ESP32 y verificar su funcionamiento mediante Monitor Serie.

- **Firmware:** [`esp32/alarma_gas/alarma_gas.ino`](../esp32/alarma_gas/alarma_gas.ino)
- **Plantilla de configuración:** [`esp32/alarma_gas/config.ejemplo.h`](../esp32/alarma_gas/config.ejemplo.h)
- **Plataforma en producción:** [https://gassafe.duckdns.org](https://gassafe.duckdns.org)
- **Informe de calibración:** [`docs/calibracion-umbral.md`](calibracion-umbral.md)

---

## 1. Requisitos de software

1. **Arduino IDE 2.x o superior** ([arduino.cc](https://www.arduino.cc/en/software)).
2. **Soporte de placas ESP32:**
   - En Arduino IDE, abrir **Archivo → Preferencias** y confirmar la URL de gestor de placas de Espressif (o buscar directamente en el Gestor de placas).
   - Abrir **Herramientas → Placa → Gestor de placas...** e instalar **`esp32`** por **Espressif Systems**.
3. **Bibliotecas necesarias** (desde **Herramientas → Administrar bibliotecas...**):
   - **`PubSubClient`** (autor: *Nick O'Leary*) — cliente MQTT.
   - **`DHT sensor library`** (autor: *Adafruit*) — lectura del sensor DHT11/DHT22.
   - **`Adafruit Unified Sensor`** (autor: *Adafruit*) — dependencia de la biblioteca DHT.
4. **Driver USB-Serie (si el sistema no detecta el puerto):** CP210x o CH340 según el chip convertidor USB de tu placa ESP32 DevKit.

---

## 2. Componentes y armado del circuito

![Diagrama de circuito final — Prototipo GasSafe (ESP32, montaje directo sin protoboard)](diagrama-circuito.jpg)

| Componente | Pines / Conexiones | Notas de montaje |
|---|---|---|
| **ESP32 DevKit (38 pines)** | Alimentación por **micro USB 5 V**; salida `3V3` (derivación directa) y pines `GND` | Usar preferentemente un cargador **5 V / 2 A** con cable USB corto; el regulador interno entrega `3,3 V`. |
| **Sensor MQ-2** (gas/humo) | `AO` → **`SP` (`GPIO36`)** · `VCC` → `3V3` (derivación directa) · `GND` → `GND` | Usar siempre un pin de **ADC1** (`SP/36`, `SN/39`, `G32–G35`), ya que ADC2 entra en conflicto con el WiFi. Al alimentar a `3,3 V` no requiere divisor de voltaje. El pin `DO` queda sin conexión. |
| **Sensor DHT11** (temperatura y humedad) | `out` → **`G4` (`GPIO4`)** · `+` → `3V3` (derivación directa) · `-` → `GND` | En `config.h` se define `TIPO_DHT DHT11` (compatible con `DHT22` si se cambia la constante). |
| **Buzzer** (alarma local) | `+` → **`G19` (`GPIO19`)** · `-` → `GND` (junto a `G19`) | Soporta buzzer pasivo (`BUZZER_PASIVO true`, tonos PWM) o activo (`false`, pulsos `HIGH/LOW`). Funciona en una tarea FreeRTOS independiente del WiFi. |
| **Cables puente (sin protoboard)** | Derivación directa de `3V3` y conexiones directas a `GND` y GPIOs | Montaje directo sin protoboard para reducir falsos contactos en el prototipo final. |

> **Verificación previa al encendido:** revisa que `3V3` y `GND` no estén invertidos en el MQ-2 ni en el DHT11 antes de conectar el cable micro USB.

---

## 3. Configuración del proyecto (`config.h`)

1. Clona el repositorio:
   ```bash
   git clone https://github.com/MansillsRich/alarma-gas.git
   cd alarma-gas
   ```
2. Copia la plantilla [`esp32/alarma_gas/config.ejemplo.h`](../esp32/alarma_gas/config.ejemplo.h) en la misma carpeta con el nombre **`esp32/alarma_gas/config.h`**.
   - `config.h` está incluido en `.gitignore` para no exponer claves reales en GitHub.
3. Edita `esp32/alarma_gas/config.h` y completa los parámetros:

   ```cpp
   // Red WiFi (solo 2,4 GHz)
   #define WIFI_SSID      "NOMBRE_DE_TU_RED"
   #define WIFI_PASSWORD  "TU_CLAVE_WIFI"

   // Broker MQTT (EMQX en AWS Lightsail)
   #define MQTT_HOST      "18.117.23.5"
   #define MQTT_PORT      1883
   #define ID_EQUIPO      "esp32-01"       // Código de serie registrado en el panel admin
   #define MQTT_USUARIO   ID_EQUIPO
   #define MQTT_CLAVE     "CLAVE_DEL_EQUIPO"
   ```

   - **Nota sobre WiFi:** la ESP32 únicamente se conecta a redes **2,4 GHz**. Si utilizas *Compartir Internet* desde un iPhone, activa la opción **Maximizar compatibilidad**.
4. Confirma que los parámetros de calibración y pines coincidan con el prototipo evaluado:
   - `PIN_MQ2 36`, `PIN_DHT 4`, `TIPO_DHT DHT11`, `PIN_BUZZER 19`, `BUZZER_PASIVO true`
   - `GAS_UMBRAL 700`
   - `GAS_HISTERESIS 150` (desactiva alarma al bajar de `550`)
   - `MQ2_CALENTAMIENTO_S 120` (2 minutos de estabilización inicial sin falsas alarmas)
   - `BUZZER_NORMALIZADO_S 60` (tono de confirmación tras 1 minuto en estado normal)
   - `INTERVALO_ENVIO_MS 2000` (telemetría cada 2 s)

---

## 4. Carga del firmware desde Arduino IDE

1. Abre [`esp32/alarma_gas/alarma_gas.ino`](../esp32/alarma_gas/alarma_gas.ino) en Arduino IDE.
2. En **Herramientas → Placa**, selecciona **ESP32 Dev Module** (dentro de `esp32`).
3. En **Herramientas → Puerto**, selecciona el puerto serie USB donde aparece conectada la ESP32.
4. Haz clic en **Subir** (*Upload*).
   - Si Arduino IDE se queda en `Connecting........`, mantén presionado el botón **BOOT** de la ESP32 durante 1–2 segundos cuando aparezca ese mensaje y luego suéltalo.

---

## 5. Verificación en Monitor Serie (`115200` baudios)

Abre **Herramientas → Monitor Serie** y ajusta la velocidad a **`115200` baudios**. Al iniciar la placa debes comprobar:

1. **Doble pitido inicial** del buzzer en `G19` (confirma que la salida sonora responde).
2. **Encabezado y motivo de reinicio (`esp_reset_reason()`):**
   ```text
   === Detector de gas - iniciando ===
   Motivo del reinicio: ENCENDIDO
   Calentando sensor MQ-2 durante 120 s...
   Conectando a la red WiFi: TU_RED
   WiFi conectado. IP: 192.168.x.x
   Conectando a EMQX en 18.117.23.5... conectado.
   ```
3. **Publicación JSON cada 2 segundos** al tópico `alarma-gas/<ID_EQUIPO>/telemetria`:
   ```text
   Enviado: {"gas":245,"umbral":700,"temp":21.4,"hum":52.0,"alarma":0,"calentando":1,"uptime":14,"rssi":-58,"reinicio":"ENCENDIDO"}
   ```
4. Transcurridos los **120 s**, `"calentando"` cambia de `1` a `0` y el dispositivo queda en monitoreo activo.
5. En [https://gassafe.duckdns.org](https://gassafe.duckdns.org), el dashboard del dispositivo vinculado debe actualizar las lecturas cada 2 s en tiempo real.

---

## 6. Diagnóstico de reinicios y problemas frecuentes

El firmware registra automáticamente el motivo de cada reinicio usando `esp_reset_reason()` tanto en el Monitor Serie como en el campo `"reinicio"` del JSON MQTT (visible en el historial del servidor y en el asistente):

| Valor en `reinicio` | Causa | Acción recomendada |
|---|---|---|
| `ENCENDIDO` | Conexión normal de alimentación | Comportamiento esperado al enchufar la placa. |
| `PIN_EN` | Se presionó el botón `EN` / reset externo | Normal al reiniciar manualmente o tras cargar firmware. |
| `BAJO_VOLTAJE` | Caída de tensión (*brownout*) al encender WiFi, MQ-2 o buzzer | **Usar un cargador 5 V / 2 A y un cable micro USB corto y de buena calidad.** Evitar puertos USB de notebook con baja corriente o cables largos/delgados. |
| `WDT_TAREA` / `WDT_INTERRUPCION` | Bloqueo de CPU por watchdog | Revisar conexiones del sensor DHT11 y estabilidad de alimentación. |
| `CRASH` | Excepción en tiempo de ejecución | Revisar salida completa en Monitor Serie a `115200` baudios. |

### Otros problemas habituales
- **No conecta a WiFi:** verificar que la red sea **2,4 GHz** y que `WIFI_SSID` / `WIFI_PASSWORD` no tengan espacios ni errores tipográficos.
- **Error MQTT `-2`:** verificar `MQTT_HOST`, puerto `1883` y conectividad de red hacia Lightsail.
- **Error MQTT `4` o `5`:** revisar `ID_EQUIPO` y `MQTT_CLAVE` en el panel de administración de GasSafe (el usuario MQTT debe coincidir con `ID_EQUIPO`).
- **DHT11 devuelve `null`:** comprobar el cable de señal en `G4` (`GPIO4`), alimentación `3,3 V` y `TIPO_DHT DHT11` en `config.h`.
