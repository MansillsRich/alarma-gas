// =====================================================================
//  config.ejemplo.h  -  Plantilla de ajustes del equipo (alarma de gas)
//  Cópiala como config.h en esta misma carpeta y completa tus claves.
//  config.h está en .gitignore: cada integrante tiene el suyo.
//  Edita SOLO este archivo para cambiar redes, claves, pines o umbrales.
//  No subas este archivo con claves reales a un repositorio público.
// =====================================================================
#pragma once

// ---------------- WiFi ----------------
// La ESP32 solo usa redes de 2.4 GHz. Si usas el hotspot del iPhone,
// activa "Maximizar compatibilidad" en Compartir Internet.
#define WIFI_SSID      "iPhone de Richard "   // ojo: el nombre lleva un espacio al final
#define WIFI_PASSWORD  "CAMBIA_ESTO"

// ---------------- MQTT (EMQX en Lightsail) ----------------
#define MQTT_HOST      "18.117.23.5"
#define MQTT_PORT      1883
#define MQTT_USUARIO   "esp32_01"             // usuario creado en EMQX (Access Control > Authentication)
#define MQTT_CLAVE     "CAMBIA_ESTO"
#define ID_EQUIPO      "esp32-01"             // aparece en el tópico y en el dashboard

// ---------------- Pines (según la ficha del proyecto) ----------------
#define PIN_MQ2        36   // VP / GPIO36, entrada analógica. ¡Usa divisor de voltaje si el MQ-2 va a 5V!
#define PIN_DHT        4    // DHT22, datos
#define PIN_SERVO      18   // señal PWM del servomotor
#define PIN_REARME     0    // botón BOOT de la placa: mantenlo 1 s para volver a abrir la llave

// ---------------- Calibración ----------------
#define GAS_UMBRAL           1800  // lectura analógica (0-4095) desde la que se considera fuga
#define GAS_HISTERESIS       150   // la alarma se apaga cuando el gas baja de (UMBRAL - HISTERESIS)
#define MQ2_CALENTAMIENTO_S  30    // segundos iniciales en que el MQ-2 se estabiliza y no dispara alarma

#define SERVO_ANGULO_ABIERTA 0     // posición de la llave abierta
#define SERVO_ANGULO_CERRADA 90    // posición de la llave cerrada

#define INTERVALO_ENVIO_MS   2000  // cada cuánto se envían datos al servidor (la ficha pide 2 s)
