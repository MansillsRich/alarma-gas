# Informe: umbral provisorio del sensor MQ-2

**Proyecto:** Alarma de gas (Programación Robótica, UCT)
**Tarea:** [P2] Calibrar umbral del sensor MQ-2
**Rama:** `test_jorge` · **Fecha:** 27-11-2026 · **Autor:** Jorge Mendoza

## Resumen

Sin la placa disponible, se dejó un umbral **provisorio** basado en rangos típicos del MQ-2 leído con la ESP32. Todavía no se calibra con mediciones reales.

## Cambios realizados

| Archivo | Antes | Ahora |
|---|---|---|
| `esp32/alarma_gas/config.ejemplo.h` | `GAS_UMBRAL 1800`, `GAS_HISTERESIS 150` | `GAS_UMBRAL 1500`, `GAS_HISTERESIS 150` (marcados como PROVISORIO) |
| `servidor/public/js/dashboard.js` | Umbral inicial del medidor: 1800 | 1500 (se usa solo hasta que llega la primera lectura) |

La lógica del firmware y del servidor no cambia: la ESP32 envía su umbral en cada lectura y el panel muestra ese valor.

## Cómo funciona el umbral

El nivel de gas es la lectura del ADC de 12 bits de la ESP32 (**0 a 4.095**). Es proporcional al voltaje de salida del MQ-2 y **no corresponde a ppm**.

| Lectura | Estado |
|---|---|
| 0 – 1.349 | Normal |
| 1.350 – 1.499 | Histéresis: mantiene el estado anterior |
| 1.500 – 4.095 | **Alarma** (evento + aviso por Telegram) |

- La alarma se **enciende** con 1.500 o más y se **apaga** al bajar de 1.350.
- Durante los primeros **120 s** después de encender, el sensor se calienta y no genera alarmas.

## Por qué 1.500

- Aire limpio (sensor estabilizado): ~100–600.
- Sensor recién encendido o con humo de cocina: ~600–1.200.
- Fuga cercana (butano de encendedor sin llama): ~1.500–4.095.

El valor 1.500 queda sobre el uso normal y bajo una fuga. Son rangos generales, no medidos con nuestra placa.

## Verificación en local

Se enviaron lecturas simuladas al webhook (`ingest.php`): 400 → 900 → 1.450 → **1.600** → 2.300 → **1.400** → **1.300** → 450.
Resultado: la alarma se registró en 1.600, siguió activa en 1.400 (histéresis) y se apagó en 1.300. Fue correcto.

## Pendiente (requiere la placa)

1. Medir la línea base en aire limpio (15–30 min).
2. Medir mientras se cocina normalmente.
3. Medir con una fuga simulada (encendedor sin llama, a 20–30 cm).
4. Definir el umbral: sobre el máximo medido cocinando y bajo el pico de fuga más bajo.
5. Copiar el valor final a `config.h` de la placa y a `config.ejemplo.h`.

Instalación: con gas licuado, a ~30 cm del suelo; con gas natural, a ~30 cm del techo. No ponerlo justo sobre quemadores u horno.

> **Advertencia:** el umbral actual no está calibrado. Podría no detectar una fuga real o dar falsas alarmas.
