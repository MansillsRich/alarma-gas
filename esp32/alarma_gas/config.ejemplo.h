// =====================================================================
//  config.ejemplo.h  -  Plantilla de ajustes del equipo (detector de gas)
//  Cópiala como config.h en esta misma carpeta y completa tus claves.
//  config.h está en .gitignore: cada integrante tiene el suyo.
//  No pongas claves reales en este archivo: sí se sube a GitHub.
// =====================================================================
#pragma once

// ---------------- WiFi ----------------
// La ESP32 solo usa redes de 2.4 GHz. Si usas el hotspot del iPhone,
// activa "Maximizar compatibilidad" en Compartir Internet.
#define WIFI_SSID      "NOMBRE_DE_TU_RED"
#define WIFI_PASSWORD  "CAMBIA_ESTO"

// ---------------- MQTT (EMQX en Lightsail) ----------------
// ID_EQUIPO y MQTT_CLAVE los entrega el panel de administración al registrar el equipo.
#define MQTT_HOST      "18.117.23.5"
#define MQTT_PORT      1883
#define ID_EQUIPO      "esp32-01"             // código de serie del equipo: va en el tópico
#define MQTT_USUARIO   ID_EQUIPO              // el usuario MQTT es el mismo código de serie
#define MQTT_CLAVE     "CAMBIA_ESTO"

// ---------------- Sensores y pines ----------------
// MQ-2: usar SOLO pines que leen con WiFi activo: SP(36), SN(39), G34, G35, G32, G33.
// El pin no debe recibir más de 3.3V: MQ-2 a 3V3, o a 5V con divisor de voltaje.
#define PIN_MQ2        36      // salida AO del MQ-2 -> pin "SP" de la placa
#define PIN_DHT        4       // pin "out" del sensor de temperatura -> G4
#define TIPO_DHT       DHT11   // DHT11 (azul) o DHT22 (blanco)

// ---------------- Calibración ----------------
#define GAS_UMBRAL           1500  // PROVISORIO (sin medir con el equipo): entre aire limpio y con gas (0-4095)
#define GAS_HISTERESIS       150   // PROVISORIO. La alerta se apaga cuando el gas baja de (UMBRAL - HISTERESIS)
#define MQ2_CALENTAMIENTO_S  120   // el MQ-2 recién encendido lee alto 1 a 2 minutos; sin alerta en ese tiempo

#define INTERVALO_ENVIO_MS   2000  // cada cuánto se envían datos al servidor (la ficha pide 2 s)
