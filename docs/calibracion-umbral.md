# Informe: calibración del umbral del sensor MQ-2

**Proyecto:** Alarma de gas (Programación Robótica, UCT)
**Tarea:** [P2] Calibrar umbral del sensor MQ-2
**Rama:** `test_jorge` · **Fecha:** 27-11-2026 · **Autor:** Jorge Mendoza

## Resumen

Se midió el sensor en aire limpio y con gas butano de encendedor (sin llama). Con esas mediciones, el umbral pasa de **1.800 a 700** y la histéresis queda en **150**. Con el valor anterior, una fuga a 20 cm no habría activado la alarma.

## Mediciones (placa real, MQ-2 + ESP32)

| Prueba | Lectura (ADC 0–4.095) |
|---|---|
| Aire limpio (después del calentamiento) | 100 – 400 |
| Butano a 20 cm, prueba 1 | 1.000 |
| Butano a 20 cm, prueba 2 | 2.000 |
| Butano a 20 cm, prueba 3 | 900 |
| Butano a 20 cm, prueba 4 | 1.126 |

## Cálculo

- Máximo en aire limpio: **400**. Pico más bajo con gas: **900**.
- El umbral queda en un punto intermedio, con margen hacia los dos lados: **700**. Son 300 sobre el aire limpio, cubriendo el ruido observado (~300), y 200 bajo el pico más bajo con gas.
- Histéresis **150**: la alarma se apaga al bajar de **550**, valor que sigue estando sobre el aire limpio.

## Cambios realizados

| Archivo | Antes | Ahora |
|---|---|---|
| `esp32/alarma_gas/config.ejemplo.h` | `GAS_UMBRAL 1800`, `GAS_HISTERESIS 150` | `GAS_UMBRAL 700`, `GAS_HISTERESIS 150` |
| `servidor/public/js/dashboard.js` | Umbral inicial del medidor: 1800 | 700 (se usa solo hasta que llega la primera lectura) |

La lógica del firmware y del servidor no cambia: la ESP32 envía su umbral en cada lectura y el panel muestra ese valor.

## Historial

| Commit | Umbral / histéresis | Motivo |
|---|---|---|
| (anterior) | 1.800 / 150 | Valor de ejemplo inicial, sin medir |
| `ff5cb1d` | 1.500 / 150 | Provisorio, basado en rangos típicos del MQ-2 (sin placa) |
| `319bf65` | **700 / 150** | Calibrado con mediciones reales |

Estado: **integrado en `main` y desplegado en producción** en [https://gassafe.duckdns.org](https://gassafe.duckdns.org).

## Rangos resultantes

| Lectura | Estado |
|---|---|
| 0 – 549 | Normal |
| 550 – 699 | Histéresis: mantiene el estado anterior |
| 700 – 4.095 | **Alarma** (evento + aviso por Telegram) |

Durante los primeros **120 s** después de encender, el sensor se calienta y no genera alarmas. La lectura es la del ADC de 12 bits de la ESP32 y **no corresponde a ppm**.

## Verificación posterior

- **Completado en hardware real:** `GAS_UMBRAL 700` y `GAS_HISTERESIS 150` ya están cargados en la placa ESP32 y validados en las pruebas funcionales **`[T1]`** (operación en aire limpio sin falsas alarmas) y **`[T2]`** (detección de gas a ~20 cm, activación de alerta y normalización automática bajo `550`). Ver detalle en [`docs/pruebas-funcionales.md`](pruebas-funcionales.md) y en el tablero [RJP- GasSafe](https://trello.com/b/gCvgNjiK/rjp-gassafe).
- **Validación futura:** **`[T7]`** prueba prolongada en cocina real con cocción normal (para confirmar que humo o vapores cotidianos no generen falsas alarmas con el umbral calibrado).

Instalación recomendada: con gas licuado, a ~30 cm del suelo; con gas natural, a ~30 cm del techo. No ponerlo justo sobre quemadores u horno.
