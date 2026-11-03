// =====================================================================
//  Detector de gas con monitoreo remoto
//  TINF1121V Programación Robótica - UCT 2026
//
//  Sensores: MQ-2 (gas/humo) y DHT11 (temperatura y humedad)
//  Función:  detecta gas y avisa; no corta el suministro.
//  Envío:    JSON por MQTT a EMQX cada 2 s (y al instante cuando cambia el estado)
//
//  Bibliotecas (Arduino IDE > Administrador de bibliotecas):
//    - PubSubClient (Nick O'Leary)
//    - DHT sensor library (Adafruit) + Adafruit Unified Sensor
//
//  Diseño: la lectura del gas corre en su propia tarea, separada del WiFi,
//  así la detección sigue funcionando aunque se caiga la red.
// =====================================================================

#include <WiFi.h>
#include <PubSubClient.h>
#include <DHT.h>

// config.h tiene las claves de cada integrante y NO se sube a GitHub.
#if __has_include("config.h")
#include "config.h"
#else
#error "Falta config.h: copia config.ejemplo.h como config.h (misma carpeta) y completa tus claves."
#endif

// Valores por defecto para un config.h antiguo que no los traiga
#ifndef TIPO_DHT
#define TIPO_DHT DHT11
#endif
#ifndef MQTT_USUARIO
#define MQTT_USUARIO ID_EQUIPO
#endif

// ---------- Estado compartido entre la tarea del sensor y loop() ----------
volatile int  gasActual      = 0;      // lectura analógica promedio del MQ-2 (0-4095)
volatile bool alarmaGas      = false;  // true mientras el gas está sobre el umbral
volatile bool calentando     = true;   // el MQ-2 se está estabilizando
volatile bool cambioDeEstado = true;   // pide un envío inmediato al servidor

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
        cambioDeEstado = true;
        Serial.println("ALERTA: gas sobre el umbral.");
      } else if (alarmaGas && gas < (GAS_UMBRAL - GAS_HISTERESIS)) {
        alarmaGas = false;
        cambioDeEstado = true;
        Serial.println("El gas volvió a un nivel normal.");
      }
    }

    vTaskDelay(pdMS_TO_TICKS(100));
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
           "\"alarma\":%d,\"calentando\":%d,\"uptime\":%lu,\"rssi\":%d}",
           (int)gasActual, GAS_UMBRAL, textoTemp, textoHum,
           alarmaGas ? 1 : 0,
           calentando ? 1 : 0,
           (unsigned long)(millis() / 1000UL),
           (int)WiFi.RSSI());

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

  dht.begin();

  // La detección arranca antes que la red y nunca depende de ella
  xTaskCreatePinnedToCore(tareaGas, "gas", 4096, NULL, 2, NULL, 1);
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
