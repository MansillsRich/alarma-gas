// =====================================================================
//  Detector de gas con monitoreo remoto
//  TINF1121V Programación Robótica - UCT 2026
//
//  Sensores: MQ-2 (gas/humo), DHT11 (temperatura y humedad) y Buzzer en G19
//  Función:  detecta gas, hace sonar alarma local escalonada y avisa por red;
//            no corta el suministro.
//  Envío:    JSON por MQTT a EMQX cada 2 s (y al instante cuando cambia el estado)
//
//  Bibliotecas (Arduino IDE > Administrador de bibliotecas):
//    - PubSubClfient (Nick O'Leary)
//    - DHT sensor library (Adafruit) + Adafruit Unified Sensor
//
//  Diseño: la lectura del gas corre en su propia tarea, separada del WiFi,
//  así la detección sigue funcionando aunque se caiga la red.
// =====================================================================

#include <WiFi.h>
#include <PubSubClient.h>
#include <DHT.h>
#include <driver/gpio.h>
#include <esp_system.h>

// Motivo del último reinicio (se imprime al arrancar y se envía en la telemetría)
const char *motivoReinicio = "?";

const char *describirReinicio(esp_reset_reason_t r) {
  switch (r) {
    case ESP_RST_POWERON:  return "ENCENDIDO";        // se conectó la alimentación
    case ESP_RST_EXT:      return "PIN_EN";           // botón EN / reset externo
    case ESP_RST_SW:       return "SOFTWARE";         // ESP.restart()
    case ESP_RST_PANIC:    return "CRASH";            // excepción / error del programa
    case ESP_RST_INT_WDT:  return "WDT_INTERRUPCION";
    case ESP_RST_TASK_WDT: return "WDT_TAREA";        // una tarea bloqueó la CPU
    case ESP_RST_WDT:      return "WDT_OTRO";
    case ESP_RST_BROWNOUT: return "BAJO_VOLTAJE";     // la alimentación cayó (brownout)
    case ESP_RST_DEEPSLEEP:return "DEEPSLEEP";
    case ESP_RST_SDIO:     return "SDIO";
    default:               return "DESCONOCIDO";
  }
}

// config.h tiene las claves de cada integrante y NO se sube a GitHub.
#if __has_include("config.h")
#include "config.h"
#else
#error "Falta config.h: copia config.ejemplo.h como config.h (misma carpeta) y completa tus claves."
#endif

// Valores por defecto para un config.h antiguo que no los traiga

// TEMPORAL (pruebas y ensayos): umbral fijo en 700 / histéresis 150,
// sin importar lo que diga config.h de cada integrante. Quitar para volver a usar config.h.
#undef GAS_UMBRAL
#define GAS_UMBRAL 700
#undef GAS_HISTERESIS
#define GAS_HISTERESIS 150
#ifndef TIPO_DHT
#define TIPO_DHT DHT11
#endif
#ifndef MQTT_USUARIO
#define MQTT_USUARIO ID_EQUIPO
#endif
#ifndef PIN_BUZZER
#define PIN_BUZZER 19
#endif
#ifndef BUZZER_PASIVO
#define BUZZER_PASIVO true
#endif
#ifndef BUZZER_NORMALIZADO_S
#define BUZZER_NORMALIZADO_S 60
#endif

// ---------- Estado compartido entre las tareas locales y loop() ----------
volatile int           gasActual             = 0;      // lectura analógica promedio del MQ-2 (0-4095)
volatile bool          alarmaGas             = false;  // true mientras el gas está sobre el umbral
volatile bool          calentando            = true;   // el MQ-2 se está estabilizando
volatile bool          cambioDeEstado        = true;   // pide un envío inmediato al servidor
volatile bool          pendienteSonidoNormal = false;  // espera tras normalizarse para sonar confirmación
volatile unsigned long instanteNormalizado   = 0;      // millis() en que el gas volvió bajo el umbral

// ---------- Objetos ----------
DHT dht(PIN_DHT, TIPO_DHT);
WiFiClient clienteWifi;
PubSubClient mqtt(clienteWifi);

char topicoTelemetria[64];
float temperatura = NAN;
float humedad = NAN;

unsigned long ultimoEnvio = 0;
unsigned long ultimoIntentoMqtt = 0;
unsigned long ultimaLecturaDht = 0;
bool wifiAntes = false;

// =====================================================================
//  Tarea del sensor de gas: lee el MQ-2 cada 100 ms
// =====================================================================
int leerGasPromedio() {
  long suma = 0;
  for (int i = 0; i < 8; i++) {
    suma += analogRead(PIN_MQ2);
  }
  return (int)(suma / 8);
}

void tareaGas(void *parametro) {
  (void)parametro;
  const unsigned long inicio = millis();

  for (;;) {
    int gas = leerGasPromedio();
    gasActual = gas;

    bool enCalentamiento = (millis() - inicio) < (MQ2_CALENTAMIENTO_S * 1000UL);
    if (calentando != enCalentamiento) {
      calentando = enCalentamiento;
      cambioDeEstado = true;
    }

    if (!enCalentamiento) {
      if (!alarmaGas && gas >= GAS_UMBRAL) {
        alarmaGas = true;
        pendienteSonidoNormal = false;
        cambioDeEstado = true;
        Serial.println("ALERTA: gas sobre el umbral.");
      } else if (alarmaGas && gas < (GAS_UMBRAL - GAS_HISTERESIS)) {
        alarmaGas = false;
        instanteNormalizado = millis();
        pendienteSonidoNormal = true;
        cambioDeEstado = true;
        Serial.print("El gas volvió a un nivel normal. Sonido de confirmación en ");
        Serial.print(BUZZER_NORMALIZADO_S);
        Serial.println(" s si se mantiene estable.");
      }
    }

    vTaskDelay(pdMS_TO_TICKS(100));
  }
}

// =====================================================================
//  Buzzer local (G19): alarma intermitente rápida a máxima potencia y
//  confirmación al minuto (60 s) de haberse normalizado. Corre en su
//  propia tarea para no depender del WiFi ni bloquear el MQ-2.
// =====================================================================
void sonarBuzzer(unsigned int frecuenciaHz) {
#if BUZZER_PASIVO
  tone(PIN_BUZZER, frecuenciaHz);
#else
  (void)frecuenciaHz;
  digitalWrite(PIN_BUZZER, HIGH);
#endif
  // Fuerza la corriente máxima de salida del GPIO en la ESP32 (~40 mA) para máximo volumen
  gpio_set_drive_capability((gpio_num_t)PIN_BUZZER, GPIO_DRIVE_CAP_3);
}

void silenciarBuzzer() {
#if BUZZER_PASIVO
  noTone(PIN_BUZZER);
#else
  digitalWrite(PIN_BUZZER, LOW);
#endif
}

// Espera en tramos de 10 ms: si cambia alarmaGas corta de inmediato
bool esperarConAlarmaActiva(unsigned long ms) {
  unsigned long t0 = millis();
  while (millis() - t0 < ms) {
    if (!alarmaGas) {
      return false;
    }
    vTaskDelay(pdMS_TO_TICKS(10));
  }
  return true;
}

// Sonido característico de "aire estabilizado" al cumplir 1 minuto normal (3 cortos ascendentes + 1 largo)
void reproducirSonidoNormalizado() {
  const unsigned int notas[]     = {2200, 2600, 3000, 3400};
  const unsigned long duracion[] = {110,  110,  110,  550};
  const unsigned long pausa[]    = {80,   80,   110,  0};

  for (int i = 0; i < 4; i++) {
    if (alarmaGas) {
      silenciarBuzzer();
      return;  // si vuelve a subir el gas en medio del tono, prioriza la alarma
    }
    sonarBuzzer(notas[i]);
    vTaskDelay(pdMS_TO_TICKS(duracion[i]));
    silenciarBuzzer();
    if (pausa[i] > 0) {
      vTaskDelay(pdMS_TO_TICKS(pausa[i]));
    }
  }
}

// Doble pitido fuerte al encender para comprobar que el buzzer en G19 responde
void probarBuzzerInicio() {
  sonarBuzzer(2800);
  delay(70);
  silenciarBuzzer();
  delay(60);
  sonarBuzzer(3200);
  delay(90);
  silenciarBuzzer();
}

void tareaBuzzer(void *parametro) {
  (void)parametro;
  bool alternarTono = false;

  for (;;) {
    if (alarmaGas) {
      int exceso = gasActual - GAS_UMBRAL;

      if (exceso < 400) {
        // Nivel 1 (apenas supera el umbral): ráfagas rápidas de 6 pitidos seguidos en frecuencia resonante
        for (int r = 0; r < 6 && alarmaGas; r++) {
          sonarBuzzer(2800);
          if (!esperarConAlarmaActiva(65)) { silenciarBuzzer(); break; }
          silenciarBuzzer();
          if (!esperarConAlarmaActiva(45)) { break; }
          if (gasActual - GAS_UMBRAL >= 400) { break; } // sube de nivel sin esperar a terminar la ráfaga
        }
        if (alarmaGas && (gasActual - GAS_UMBRAL < 400)) {
          esperarConAlarmaActiva(130);
        }
      } else if (exceso < 900) {
        // Nivel 2 (gas subiendo): repetición intermitente continua muy rápida (~11 pulsos/s)
        sonarBuzzer(3100);
        if (!esperarConAlarmaActiva(50)) { silenciarBuzzer(); continue; }
        silenciarBuzzer();
        esperarConAlarmaActiva(40);
      } else {
        // Nivel 3 (peligro crítico): ráfaga intermitente frenética alternando picos de máxima potencia (~15 pulsos/s)
        sonarBuzzer(alternarTono ? 3450 : 2800);
        alternarTono = !alternarTono;
        if (!esperarConAlarmaActiva(40)) { silenciarBuzzer(); continue; }
        silenciarBuzzer();
        esperarConAlarmaActiva(25);
      }
    } else {
      silenciarBuzzer();
      alternarTono = false;

      if (pendienteSonidoNormal && (millis() - instanteNormalizado >= (BUZZER_NORMALIZADO_S * 1000UL))) {
        pendienteSonidoNormal = false;
        Serial.println("Confirmación sonora: 1 minuto con gas normalizado.");
        reproducirSonidoNormalizado();
      }

      vTaskDelay(pdMS_TO_TICKS(40));
    }
  }
}

// =====================================================================
//  Red: WiFi y MQTT sin bloquear
// =====================================================================
const char *describirEstadoMqtt(int estado) {
  switch (estado) {
    case -4: return "el servidor no respondió a tiempo";
    case -3: return "se perdió la conexión";
    case -2: return "no se pudo abrir la conexión (revisa IP, puerto 1883 y el firewall de Lightsail)";
    case -1: return "desconectado";
    case 1:  return "protocolo no aceptado";
    case 2:  return "ID de cliente rechazado";
    case 3:  return "broker no disponible";
    case 4:  return "usuario o clave incorrectos";
    case 5:  return "no autorizado (revisa el usuario en EMQX o el equipo en el panel de administración)";
    default: return "error desconocido";
  }
}

void revisarWifi() {
  bool wifiAhora = (WiFi.status() == WL_CONNECTED);
  if (wifiAhora && !wifiAntes) {
    Serial.print("WiFi conectado. IP: ");
    Serial.println(WiFi.localIP());
  } else if (!wifiAhora && wifiAntes) {
    Serial.println("WiFi desconectado. Reintentando en segundo plano...");
  }
  wifiAntes = wifiAhora;
}

void mantenerMqtt() {
  if (WiFi.status() != WL_CONNECTED || mqtt.connected()) {
    return;
  }
  unsigned long ahora = millis();
  if (ultimoIntentoMqtt != 0 && ahora - ultimoIntentoMqtt < 5000) {
    return;
  }
  ultimoIntentoMqtt = ahora;

  Serial.print("Conectando a EMQX en ");
  Serial.print(MQTT_HOST);
  Serial.print("... ");
  if (mqtt.connect(ID_EQUIPO, MQTT_USUARIO, MQTT_CLAVE)) {
    Serial.println("conectado.");
    cambioDeEstado = true;          // envía el estado actual de inmediato
  } else {
    int estado = mqtt.state();
    Serial.print("falló (");
    Serial.print(estado);
    Serial.print(": ");
    Serial.print(describirEstadoMqtt(estado));
    Serial.println("). Reintento en 5 s.");
  }
}

// =====================================================================
//  Lecturas y envío
// =====================================================================
void leerDht() {
  float t = dht.readTemperature();
  float h = dht.readHumidity();
  if (isnan(t) || isnan(h)) {
    Serial.println("Sensor DHT sin lectura válida (revisa el cable 'out', la alimentación y TIPO_DHT en config.h).");
  }
  temperatura = t;   // si falla se envía null y el dashboard lo muestra como sin dato
  humedad = h;
}

void publicarTelemetria() {
  char textoTemp[12];
  char textoHum[12];
  if (isnan(temperatura)) {
    strcpy(textoTemp, "null");
  } else {
    snprintf(textoTemp, sizeof(textoTemp), "%.1f", temperatura);
  }
  if (isnan(humedad)) {
    strcpy(textoHum, "null");
  } else {
    snprintf(textoHum, sizeof(textoHum), "%.1f", humedad);
  }

  char payload[220];
  snprintf(payload, sizeof(payload),
           "{\"gas\":%d,\"umbral\":%d,\"temp\":%s,\"hum\":%s,"
           "\"alarma\":%d,\"calentando\":%d,\"uptime\":%lu,\"rssi\":%d,\"reinicio\":\"%s\"}",
           (int)gasActual, GAS_UMBRAL, textoTemp, textoHum,
           alarmaGas ? 1 : 0,
           calentando ? 1 : 0,
           (unsigned long)(millis() / 1000UL),
           (int)WiFi.RSSI(),
           motivoReinicio);

  if (mqtt.publish(topicoTelemetria, payload)) {
    Serial.print("Enviado: ");
    Serial.println(payload);
  } else {
    Serial.println("No se pudo publicar el mensaje.");
  }
}

// =====================================================================
//  setup y loop
// =====================================================================
void setup() {
  Serial.begin(115200);
  delay(200);
  Serial.println();
  Serial.println("=== Detector de gas - iniciando ===");
  motivoReinicio = describirReinicio(esp_reset_reason());
  Serial.print("Motivo del reinicio: ");
  Serial.println(motivoReinicio);

#if !BUZZER_PASIVO
  pinMode(PIN_BUZZER, OUTPUT);
  digitalWrite(PIN_BUZZER, LOW);
#endif
  probarBuzzerInicio();

  dht.begin();

  // La detección y la alarma sonora arrancan antes que la red y nunca dependen de ella
  xTaskCreatePinnedToCore(tareaGas, "gas", 4096, NULL, 2, NULL, 1);
  xTaskCreatePinnedToCore(tareaBuzzer, "buzzer", 4096, NULL, 2, NULL, 1);
  Serial.print("Calentando sensor MQ-2 durante ");
  Serial.print(MQ2_CALENTAMIENTO_S);
  Serial.println(" s...");

  snprintf(topicoTelemetria, sizeof(topicoTelemetria), "alarma-gas/%s/telemetria", ID_EQUIPO);

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  Serial.print("Conectando a la red WiFi: ");
  Serial.println(WIFI_SSID);

  mqtt.setServer(MQTT_HOST, MQTT_PORT);
  mqtt.setBufferSize(512);
  mqtt.setKeepAlive(15);
  mqtt.setSocketTimeout(5);
}

void loop() {
  revisarWifi();
  mantenerMqtt();
  mqtt.loop();

  unsigned long ahora = millis();

  if (ahora - ultimaLecturaDht >= 2000) {   // el DHT no admite lecturas más rápidas
    ultimaLecturaDht = ahora;
    leerDht();
  }

  if (mqtt.connected() && (cambioDeEstado || ahora - ultimoEnvio >= INTERVALO_ENVIO_MS)) {
    cambioDeEstado = false;
    ultimoEnvio = ahora;
    publicarTelemetria();
  }

  delay(10);
}
