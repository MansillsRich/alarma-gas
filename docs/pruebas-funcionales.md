# Pruebas Funcionales y Trazabilidad — GasSafe

Registro técnico de las pruebas funcionales ejecutadas sobre la versión evaluada (E3) del sistema **GasSafe**, incluyendo la trazabilidad de la calibración del sensor MQ-2 y la validación de hogar compartido.

- **Tablero Trello con evidencias:** [RJP- GasSafe](https://trello.com/b/gCvgNjiK/rjp-gassafe)
- **Plataforma en producción:** [https://gassafe.duckdns.org](https://gassafe.duckdns.org)
- **Informe de calibración MQ-2:** [`docs/calibracion-umbral.md`](calibracion-umbral.md)
- **Guía de instalación ESP32:** [`docs/instalacion-esp32.md`](instalacion-esp32.md)

---

## 1. Casos de prueba principales (`T1` – `T4`)

| ID | Prueba | Condición de prueba | Resultado esperado | Resultado observado | Estado y evidencia |
|---|---|---|---|---|---|
| **T1** | **Funcionamiento normal** | Placa ESP32 energizada en aire limpio tras completar los 120 s de calentamiento del MQ-2, conectada por WiFi a EMQX y visible en `gassafe.duckdns.org`. | Lecturas estables bajo el umbral (`700`), sin falsas alarmas locales ni notificaciones, telemetría publicada cada 2 s y dashboard actualizado en vivo. | Lecturas en aire limpio en rango **`100–400`** (ADC 0–4.095), temperatura y humedad reportadas correctamente, cero falsas alarmas y actualización continua en el medidor numérico y gráficos. | **Verificada** · [Trello `RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe) |
| **T2** | **Detección de gas** | Exposición controlada del sensor MQ-2 a gas butano de encendedor (sin llama) a ~20 cm de distancia y posterior ventilación a aire limpio. | Al superar `GAS_UMBRAL = 700`, activa alarma sonora local escalonada en buzzer (`G19`), cambia estado a `¡PELIGRO!` en dashboard, envía aviso por Telegram y dispara llamada Twilio Voice. Al ventilar y bajar de `550` (`700 - 150`), silencia la alarma y emite confirmación sonora al cumplirse 60 s estable. | Tras aplicar `[P2]` (`700 / 150`), las lecturas con butano alcanzaron **`900–2.000`**, activando de inmediato el buzzer en `G19`, el estado de alerta en el dashboard y las notificaciones remotas. Al retirar el gas y descender bajo `550`, el sistema se normalizó automáticamente sin rebotes. | **Verificada** · [Trello `RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe) |
| **T3** | **Pérdida de WiFi** | Desconexión intencional del punto de acceso WiFi mientras el prototipo opera normalmente y exposición al sensor durante la desconexión, seguido de restauración de la red. | La detección de gas y el buzzer local siguen operativos (corren en tareas FreeRTOS separadas de WiFi/MQTT); el servidor detecta desconexión tras el tiempo configurado; al volver la red, la ESP32 reconecta automáticamente sin reiniciar. | La alarma sonora local respondió sin demora durante el corte de red. El sistema reportó pérdida de conexión y, al restablecer el WiFi, la ESP32 reconectó automáticamente a WiFi y EMQX retomando el envío JSON cada 2 s. | **Verificada** · [Trello `RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe) |
| **T4** | **Corte de energía** | Desconexión física de la alimentación USB de la ESP32 y posterior reconexión eléctrica. | Al volver la energía, la placa arranca sola, emite doble pitido inicial de prueba de buzzer, registra `esp_reset_reason()` (`ENCENDIDO`), ejecuta el calentamiento de 120 s sin falsas alarmas y reconecta automáticamente a WiFi y MQTT. | Rearranque limpio confirmado en Monitor Serie (`Motivo del reinicio: ENCENDIDO`) y en la telemetría MQTT (`"reinicio":"ENCENDIDO"`). Reconexión automática al servidor y reanudación del monitoreo en el dashboard. | **Verificada** · [Trello `RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe) |

---

## 2. Trazabilidad del hallazgo y mejora de calibración (`[P2]`)

Durante las pruebas iniciales sobre hardware real se documentó un ciclo completo de detección de defecto, corrección técnica y re-verificación:

1. **Hallazgo inicial:** Con el valor por defecto inicial (`GAS_UMBRAL = 1800`), las pruebas con gas butano a ~20 cm producían lecturas entre `900` y `2.000`, por lo que una fuga real a esa distancia podía no superar el umbral y no disparar la alarma.
2. **Mejora aplicada (`[P2]`):** Se realizaron mediciones sistemáticas en aire limpio (`100–400`) y con butano a 20 cm (`900`, `1.000`, `1.126`, `2.000`), definiendo **`GAS_UMBRAL = 700`** y **`GAS_HISTERESIS = 150`** (apagado bajo `550`), tanto en el firmware ESP32 como en el valor inicial del medidor web (`servidor/public/js/dashboard.js`). Ver cálculo completo y commits en [`docs/calibracion-umbral.md`](calibracion-umbral.md).
3. **Repetición verificada en `[T2]`:** Con `700 / 150` integrado en `main`, cargado en la placa real y desplegado en `https://gassafe.duckdns.org`, se repitió la prueba `[T2]` confirmando disparo inmediato ante gas, alerta remota y normalización limpia bajo `550`, además de cero falsas alarmas en `[T1]`.

---

## 3. Prueba de plataforma web: Hogar compartido (`[T8]` / `[P15]`)

| ID | Prueba | Condición de prueba | Resultado esperado | Resultado observado | Estado y evidencia |
|---|---|---|---|---|---|
| **T8** | **Hogar compartido (hasta 6 personas)** | Un usuario **Titular** tiene un hogar con un dispositivo GasSafe activo. Otros usuarios escanean el mismo código QR del dispositivo (`vincular.php`) para solicitar acceso como **Familiar** hasta alcanzar el límite de **6 personas por hogar** (titular + 5 familiares). | Cada solicitud queda pendiente hasta que el titular la aprueba en `hogar.php`; los familiares aprobados ven el dashboard en vivo y reciben alertas; al intentar superar 6 integrantes en el mismo hogar, el sistema bloquea nuevas incorporaciones. | Flujo de solicitud por QR, aprobación del titular, visualización compartida del mismo detector en tiempo real y límite máximo de 6 personas por hogar verificados correctamente en producción (`https://gassafe.duckdns.org`). | **Verificada** · [Trello `RJP- GasSafe`](https://trello.com/b/gCvgNjiK/rjp-gassafe) |

---

## 4. Validación futura planificada

- **`[T7]` Prueba en cocina real:** validación prolongada en ambiente de cocina cotidiana con cocción habitual para confirmar que vapores o humo normal no generen falsas alarmas con el umbral calibrado (`700 / 150`).
