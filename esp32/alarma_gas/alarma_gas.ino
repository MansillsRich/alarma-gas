// =====================================================================
//  Alarma de gas con corte automático y monitoreo remoto
//  TINF1121V Programación Robótica - UCT 2026
//
//  Sensores: MQ-2 (gas/humo), DHT11 (temperatura y humedad)
//  Actuador: servomotor que cierra la llave de paso
//  Envío:    JSON por MQTT a EMQX cada 2 s (y al instante cuando cambia el estado)
//
//  Bibliotecas (Arduino IDE > Administrador de bibliotecas):
//    - PubSubClient (Nick O'Leary)
//    - DHT sensor library (Adafruit) + Adafruit Unified Sensor
//    - ESP32Servo (Kevin Harrington)
//
//  Diseño: la lógica de seguridad (leer gas y cerrar la llave) corre en su
//  propia tarea, separada del WiFi. Así el corte funciona aunque se caiga
//  la red o el servidor.
// =====================================================================

#include <WiFi.h>
#include <PubSubClient.h>
#include <DHT.h>
#include <ESP32Servo.h>
#include <Preferences.h>

// config.h tiene las claves de cada integrante y NO se sube a GitHub.
#if __has_include("config.h")
#include "config.h"
#else
#error "Falta config.h: copia config.ejemplo.h como config.h (misma carpeta) y completa tus claves."
#endif

// Modelo del sensor de temperatura: DHT11 (azul) o DHT22 (blanco). Se elige en config.h.
#ifndef TIPO_DHT
#define TIPO_DHT DHT11
#endif

// ---------- Estado compartido entre la tarea de seguridad y loop() ----------
volatile int  gasActual      = 0;      // lectura analógica promedio del MQ-2 (0-4095)
volatile bool alarmaGas      = false;  // true mientras el gas está sobre el umbral
volatile bool valvulaCerrada = false;  // queda cerrada hasta el rearme manual
volatile bool calentando     = true;   // el MQ-2 se está estabilizando
volatile bool cambioDeEstado = true;   // pide un envío inmediato al servidor

// ---------- Objetos ----------
DHT dht(PIN_DHT, TIPO_DHT);
Servo servoValvula;
Preferences memoria;                   // guarda el estado de la llave si se corta la luz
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
//  Llave de paso
// =====================================================================
void cerrarValvula() {
  servoValvula.write(SERVO_ANGULO_CERRADA);
  valvulaCerrada = true;
  memoria.putBool("cerrada", true);
}

void abrirValvula() {
  servoValvula.write(SERVO_ANGULO_ABIERTA);
  valvulaCerrada = false;
  memoria.putBool("cerrada", false);
}

// =====================================================================
//  Tarea de seguridad: lee el MQ-2 cada 100 ms y cierra la llave
// =====================================================================
int leerGasPromedio() {
  long suma = 0;
  for (int i = 0; i < 8; i++) {
    suma += analogRead(PIN_MQ2);
  }
  return (int)(suma / 8);
}

void tareaSeguridad(void *parametro) {
  (void)parametro;
  const unsigned long inicio = millis();
  int ciclosBotonPresionado = 0;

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
        if (!valvulaCerrada) {
          cerrarValvula();
        }
        cambioDeEstado = true;
      } else if (alarmaGas && gas < (GAS_UMBRAL - GAS_HISTERESIS)) {
        alarmaGas = false;            // el gas bajó, pero la llave sigue cerrada
        cambioDeEstado = true;
      }
    }

    // Rearme manual: mantener BOOT presionado ~1 s, solo si el gas ya está normal
    if (digitalRead(PIN_REARME) == LOW) {
      ciclosBotonPresionado++;
    } else {
      ciclosBotonPresionado = 0;
    }
    if (ciclosBotonPresionado == 10) {
      if (valvulaCerrada && !alarmaGas && !enCalentamiento) {
        abrirValvula();
        cambioDeEstado = true;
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
    case 5:  return "no autorizado (revisa el usuario en EMQX)";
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
           "\"valvula\":\"%s\",\"alarma\":%d,\"calentando\":%d,\"uptime\":%lu}",
           (int)gasActual, GAS_UMBRAL, textoTemp, textoHum,
           valvulaCerrada ? "cerrada" : "abierta",
           alarmaGas ? 1 : 0,
           calentando ? 1 : 0,
           (unsigned long)(millis() / 1000UL));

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
  Serial.println("=== Alarma de gas - iniciando ===");

  pinMode(PIN_REARME, INPUT_PULLUP);
  dht.begin();

  // Servo y estado de la llave guardado antes del último apagado
  memoria.begin("alarma-gas", false);
  servoValvula.setPeriodHertz(50);
  servoValvula.attach(PIN_SERVO, 500, 2400);
  if (memoria.getBool("cerrada", false)) {
    servoValvula.write(SERVO_ANGULO_CERRADA);
    valvulaCerrada = true;
    Serial.println("La llave quedó CERRADA antes del reinicio. Mantén BOOT 1 s para abrirla.");
  } else {
    servoValvula.write(SERVO_ANGULO_ABIERTA);
    valvulaCerrada = false;
  }

  // La seguridad arranca antes que la red y nunca depende de ella
  xTaskCreatePinnedToCore(tareaSeguridad, "seguridad", 4096, NULL, 2, NULL, 1);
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