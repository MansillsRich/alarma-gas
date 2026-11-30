# Detector de gas con monitoreo remoto

Proyecto de Programación Robótica (TINF1121V), Universidad Católica de Temuco.
Equipo: Jorge Mendoza, Pedro Huaiquiche y Richard Mansilla.

Una ESP32 con un sensor MQ-2 detecta gas y mide temperatura y humedad con un DHT11.
Los datos llegan a una plataforma web donde cada familia crea su cuenta, registra el
hogar de su adulto mayor, vincula el detector y ve su estado desde cualquier lugar.
El equipo **solo monitorea**: detecta y avisa, no corta el suministro de gas.

```
ESP32 + sensores ──MQTT──▶ EMQX ──webhook──▶ ingest.php ──▶ MariaDB ◀── panel y dashboard (con inicio de sesión)
                                                                 │
                                                              bot.php ──▶ Telegram (mensajes) y CallMeBot (llamadas)
                           └──────────────── instancia Lightsail (Ubuntu) ─────────────────┘
```

## Qué hace la plataforma

- **Cuentas:** registro con correo y contraseña, inicio de sesión y perfil.
- **Hogares:** cada cuenta crea hogares ("Casa de mamá") con la persona que vive ahí y su teléfono.
- **Equipos:** se activan escaneando el QR de la caja con la cámara del celular (o escribiendo
  su código); si la cuenta no tiene hogar, se crea en el mismo paso. Cada hogar ve solo sus
  equipos, y el titular puede desvincular uno para que otra cuenta lo active.
- **Familia:** el titular agrega familiares por correo; ellos ven el estado, pero no cambian nada.
- **Dashboard por equipo:** nivel de gas, temperatura, humedad, señal WiFi, historial y eventos,
  actualizado cada 2 s. Durante una detección muestra botones para llamar a Bomberos (132),
  a la persona del hogar y al SAMU (131).
- **Avisos por Telegram:** cada persona conecta su Telegram desde **Perfil** y recibe las alertas
  de gas, los cortes de conexión del equipo, su normalización y un resumen diario (cuántas
  alertas hubo, temperatura, humedad y cortes). Al bot se le puede escribir `/estado` y `/resumen`.
- **Llamada de voz:** si una persona la activa, en una alerta de gas un bot la llama por Telegram
  y le dice qué pasa (servicio gratuito CallMeBot).
- **Administración:** el equipo del proyecto registra equipos nuevos, imprime sus etiquetas QR y
  entrega sus credenciales.

Seguridad incluida, sin costo: HTTPS con Let's Encrypt, contraseñas cifradas, protección CSRF,
límite de intentos de inicio de sesión, sesiones seguras, una clave MQTT distinta por equipo y
enlaces de un solo uso (30 minutos) para conectar Telegram.

## Estructura del repositorio

```
esp32/alarma_gas/
    alarma_gas.ino        firmware (Arduino IDE)
    config.ejemplo.h      plantilla de claves y pines -> se copia como config.h (no se sube)
servidor/
    instalar.sh           prepara una instancia nueva desde cero
    actualizar.sh         git pull + actualización de la base de datos
    https.sh              HTTPS gratuito con un dominio de DuckDNS y Let's Encrypt
    telegram.sh           conecta el bot de Telegram e instala su servicio
    bot.php               servicio del bot: avisos, comandos, desconexiones, resumen diario y soporte en vivo
    avisos.php            textos de los avisos y envío a Telegram / CallMeBot
    crear_admin.php       da permisos de administrador a una cuenta
    base_datos.sql        tablas (se aplican con migrar.php)
    funciones.php, sesion.php, plantilla.php, equipos.php   código compartido
    config.ejemplo.php    plantilla -> instalar.sh crea config.php (no se sube)
    public/               lo único que Apache publica
        login.php, registro.php, perfil.php, salir.php     cuentas
        panel.php, hogar.php, vincular.php                  hogares y equipos
        dispositivo.php, api.php                            dashboard de un equipo
        soporte.php                                         soporte en vivo (pestaña de Michi <-> Telegram)
        admin.php, etiqueta.php                             registro de equipos y etiquetas QR
        ingest.php                                          recibe los datos desde EMQX
        emqx_auth.php, emqx_acl.php                         EMQX valida cada equipo aquí
herramientas/
    simular_esp32.py      simula la placa para probar sin hardware
```

Los archivos con claves (`config.h` y `config.php`) están en `.gitignore`.

---

## 1. Actualizar la instancia que ya está funcionando

1. En el Mac, sube los cambios:

   ```bash
   cd ~/Documents/Projects/alarma-gas
   git add -A
   git commit -m "Activación con QR, desvincular equipos y avisos por Telegram"
   git push
   ```

2. En la instancia (por SSH), trae los cambios y actualiza la base de datos:

   ```bash
   cd /var/www/alarma-gas
   bash servidor/actualizar.sh
   ```

3. Si es la primera vez, crea tu cuenta de administrador (si no existe, pide nombre y contraseña):

   ```bash
   php servidor/crear_admin.php tu@correo.cl
   ```

4. Para los avisos por Telegram, sigue el paso 2.6 (crear el bot y ejecutar `telegram.sh`).

## 2. Preparar una instancia nueva

### 2.1 Firewall de Lightsail

En la instancia, pestaña **Networking > IPv4 Firewall**:

| Aplicación | Puerto | Para qué | Origen |
|---|---|---|---|
| SSH | 22 | tu terminal | ya viene |
| HTTP | 80 | la plataforma y la validación de Let's Encrypt | cualquiera |
| HTTPS | 443 | la plataforma con candado | cualquiera |
| Custom TCP | 1883 | MQTT de los equipos | cualquiera (protegido con clave por equipo) |

El panel de EMQX (18083) no necesita estar abierto: se usa con un túnel SSH (paso 2.5).

### 2.2 Clonar e instalar

```bash
ssh-keygen -t ed25519 -C "lightsail-alarma-gas" -f ~/.ssh/github_alarma_gas -N ""
cat ~/.ssh/github_alarma_gas.pub      # pégala en GitHub > Settings > Deploy keys (solo lectura)
printf 'Host github.com\n    IdentityFile ~/.ssh/github_alarma_gas\n    IdentitiesOnly yes\n' >> ~/.ssh/config
chmod 600 ~/.ssh/config
sudo mkdir -p /var/www/alarma-gas && sudo chown ubuntu:ubuntu /var/www/alarma-gas
git clone git@github.com:MansillsRich/alarma-gas.git /var/www/alarma-gas
cd /var/www/alarma-gas
sudo bash servidor/instalar.sh
php servidor/crear_admin.php tu@correo.cl
```

`instalar.sh` instala swap, Apache, PHP, MariaDB y EMQX, crea la base de datos y muestra el
**token** que EMQX debe enviar. Para volver a verlo: `sudo cat /root/alarma-gas-credenciales.txt`.

### 2.3 HTTPS gratuito

1. Entra a [duckdns.org](https://www.duckdns.org) con tu cuenta de GitHub o Google.
2. Crea un subdominio (por ejemplo `alarmagas-uct`), escribe `18.117.23.5` en **current ip** y
   presiona **update ip**. La IP es estática, así que no hay que actualizarla después.
3. Revisa que el puerto 443 esté abierto en Lightsail (tabla del paso 2.1).
4. En la instancia:

   ```bash
   cd /var/www/alarma-gas
   sudo bash servidor/https.sh alarmagas-uct.duckdns.org tu@correo.cl
   ```

Desde ahí la plataforma queda en `https://alarmagas-uct.duckdns.org/`, las visitas por `http://`
se redirigen solas y el certificado se renueva automáticamente. EMQX sigue enviando los datos
a `http://127.0.0.1/ingest.php` dentro de la instancia, sin cambios.

### 2.4 Abrir el panel de EMQX

En el Mac, abre un túnel y deja esa ventana abierta:

```bash
ssh -L 18083:localhost:18083 emqx
```

Luego entra a `http://localhost:18083` (la primera vez: `admin` / `public`).

### 2.5 Configurar EMQX

En todos los casos, la cabecera `X-Token` lleva el token de `/root/alarma-gas-credenciales.txt`.

1. **Webhook** (los datos llegan a la plataforma). *Integration > Webhooks > Create Webhook*:
   - Disparador: mensajes publicados, filtro de tópico `alarma-gas/+/telemetria`
   - `POST` a `http://127.0.0.1/ingest.php`, cabecera `X-Token`
2. **Usuarios de prueba.** *Access Control > Authentication > Create > Password-Based > Built-in Database*.
   En **Users** agrega `tester` (para el simulador).
3. **Clave propia por equipo.** *Access Control > Authentication > Create > Password-Based > HTTP Server*:
   - `POST` a `http://127.0.0.1/emqx_auth.php`
   - Cabeceras: `Content-Type: application/json` y `X-Token`
   - Body: `{"username": "${username}", "password": "${password}"}`

   Si el usuario es un equipo registrado, la plataforma valida su clave; si no (por ejemplo
   `tester`), responde *ignore* y EMQX prueba la base interna.
4. **Cada equipo publica solo en su tópico.** *Access Control > Authorization > Create > HTTP Server*:
   - `POST` a `http://127.0.0.1/emqx_acl.php`, mismas cabeceras
   - Body: `{"username": "${username}", "topic": "${topic}", "action": "${action}"}`
   - En la lista de *Authorization*, déjalo **primero**, por encima de *File*: las fuentes se
     revisan en orden y *File* permite todo por defecto.

### 2.6 Avisos por Telegram y llamadas

1. En Telegram abre **@BotFather**, envía `/newbot`, elige un nombre visible (por ejemplo
   *Alarma de Gas UCT*) y un usuario que termine en `bot` (por ejemplo `AlarmaGasUCTBot`).
   BotFather responde con un **token** como `123456789:AAH...`. Es una clave: no la subas a
   GitHub ni la compartas.
2. En la instancia:

   ```bash
   cd /var/www/alarma-gas
   sudo bash servidor/telegram.sh 123456789:AAH...
   ```

   El script comprueba el token, lo guarda en `servidor/config.php` (que no se sube) e instala
   el servicio `alarma-gas-bot`, que arranca solo con la instancia. No hace falta HTTPS: el bot
   le pregunta a Telegram por mensajes nuevos cada pocos segundos.
3. Cada persona entra a **Perfil > Avisos por Telegram > Conectar Telegram**, toca
   **Abrir Telegram** (o escanea el QR desde el computador) y presiona **Iniciar** en el bot.
4. Para la **llamada de voz**: la persona abre [@CallMeBot_txtbot](https://t.me/CallMeBot_txtbot)
   en Telegram, toca **Iniciar** (autoriza las llamadas una sola vez) y en su Perfil escribe su
   `@usuario` de Telegram y activa **Llamarme cuando se detecte gas**. Con **Probar la llamada**
   se comprueba que funciona.

Qué avisa el bot:

| Evento | A quién |
|---|---|
| Gas sobre el umbral (alerta) y gas normalizado | todos los del hogar con Telegram conectado |
| Equipo sin datos por 5 minutos y su vuelta | todos los del hogar con Telegram conectado |
| Reinicio del equipo | quienes dejaron activados esos avisos en Perfil |
| Llamada de voz en una alerta | quienes la activaron (máximo una cada 10 minutos por equipo) |
| Resumen del día | a la hora que cada persona elige en Perfil |

La llamada de CallMeBot suena en la app de Telegram, no como llamada telefónica normal, y
como es un servicio gratuito compartido puede tardar unos segundos. Una llamada a un número
de teléfono común necesita un servicio pagado (por ejemplo Twilio).

Ver lo que hace el bot: `sudo journalctl -u alarma-gas-bot -f`.

**Soporte en vivo (pestaña de Michi).** Los mensajes que la gente escribe en **Michi > Soporte en vivo**
llegan a un chat de Telegram del equipo; para contestar, usar **Responder** sobre el mensaje y la
respuesta aparece en la web. Para activarlo:

1. Crear un grupo de Telegram con el equipo y agregar el bot (sirve también el chat de una sola persona).
2. Obtener el ID del chat: detener el bot (`sudo systemctl stop alarma-gas-bot`), escribir algo en el
   grupo y abrir `https://api.telegram.org/bot<TOKEN>/getUpdates`; el ID es `chat.id` (en grupos empieza
   con `-`). Para una persona que ya conectó Telegram en Perfil: `SELECT telegram_chat_id FROM usuarios WHERE email = '...'`.
3. Agregar a `servidor/config.php` la línea `define('SOPORTE_CHAT_ID', -100...);` y
   `sudo systemctl restart alarma-gas-bot`. Sin esa línea la pestaña no aparece.

## 3. Registrar un equipo y vincularlo a un hogar

1. Con la cuenta de administrador, entra a **Equipos** y presiona **Registrar equipo**.
   - Para la placa que ya está programada, escribe su `ID_EQUIPO` (`esp32-01`).
   - Para un equipo nuevo, déjalo vacío y se genera un código (por ejemplo `ag-7k3p92`).
2. Copia la **clave MQTT** (se muestra una sola vez) y pon las líneas que aparecen en el
   `config.h` de ese equipo. Si pierdes la clave, usa **Nueva clave MQTT**.
3. Presiona **Imprimir etiqueta con QR para la caja** (o **Etiqueta QR** en la tabla). La
   etiqueta trae el QR y el **código de vinculación** (por ejemplo `AB12-CD34`). Ábrela con la
   IP pública o el dominio: el QR apunta a la dirección con que abriste la página.
4. El cliente escanea el QR con la cámara del celular: se abre la plataforma, crea su cuenta
   (o inicia sesión), elige o crea su hogar y el equipo queda vinculado. Sin cámara, entra a
   **Agregar equipo** y escribe el código.

La plataforma descarta los datos de equipos no registrados. Un hogar solo ve los datos
desde que vinculó el equipo; si el equipo pasa a otra familia, no ve el historial anterior.

**Desvincular:** el titular del hogar presiona **Desvincular** en la página del hogar o en
**Ajustes del equipo** al final de su dashboard. El equipo queda libre y otra cuenta puede
activarlo con el mismo QR. El administrador también puede usar **Liberar** en **Equipos**.

## 4. Firmware de la ESP32

1. En Arduino IDE instala **PubSubClient** (Nick O'Leary) y **DHT sensor library**
   (Adafruit, acepta instalar *Adafruit Unified Sensor*).
2. En `esp32/alarma_gas/` copia `config.ejemplo.h` como `config.h` y completa el WiFi y las
   líneas que entregó el panel de administración.
3. Conexiones:

   | Componente | Pin ESP32 | Alimentación |
   |---|---|---|
   | MQ-2, salida AO | SP (GPIO36) | 3V3 (o 5V con divisor de voltaje en AO) |
   | DHT11, out | G4 | 3V3 |

   El MQ-2 solo puede ir en SP, SN, G32, G33, G34 o G35: los demás pines analógicos dejan de
   leer cuando la ESP32 usa WiFi. Ningún pin debe recibir más de 3.3V.
4. Sube el código y abre el monitor serie a 115200: deberías ver `WiFi conectado`,
   `Conectando a EMQX... conectado.` y una línea `Enviado: {...}` cada 2 s.
5. Calibra `GAS_UMBRAL` en `config.h`: entre la lectura en aire limpio (después de 2 minutos)
   y la lectura con el gas de un encendedor cerca, sin encenderlo.

## 5. Probar sin la placa

```bash
python3 -m venv ~/.venvs/alarma-gas
~/.venvs/alarma-gas/bin/pip install paho-mqtt
~/.venvs/alarma-gas/bin/python herramientas/simular_esp32.py --usuario tester --clave 'CLAVE_DE_TESTER'
```

El simulador publica como `esp32-01`, así que ese equipo debe estar registrado y vinculado.
Para simular otro equipo: `--equipo ag-7k3p92 --usuario ag-7k3p92 --clave 'SU_CLAVE_MQTT'`.

## 6. Flujo de trabajo diario

```bash
# En el Mac
git pull
# ...editar...
git add -A && git commit -m "Describe el cambio" && git push

# En la instancia
cd /var/www/alarma-gas && bash servidor/actualizar.sh
```

No edites archivos directamente en la instancia: `actualizar.sh` lo detecta y avisa.
Si cambian las tablas, agreguen los `ALTER TABLE ... IF NOT EXISTS` al final de `servidor/base_datos.sql`.

## 7. Solución de problemas

| Síntoma | Qué revisar |
|---|---|
| Monitor serie: `falló (-2...)` | IP en `config.h` y puerto 1883 abierto en Lightsail |
| Monitor serie: `falló (4...)` o `(5...)` | usuario y clave MQTT; que el equipo esté registrado en **Equipos** |
| El dashboard sigue en "Esperando la primera lectura" | el equipo debe estar registrado y vinculado; revisa el webhook y su token en EMQX |
| `Sensor DHT sin lectura válida` | cable `out` en G4, alimentación 3V3 y `TIPO_DHT DHT11` |
| El gas marca alto apenas enciende | es el calentamiento del MQ-2 (2 minutos) |
| "Demasiados intentos fallidos" | espera 15 minutos o borra los intentos: `sudo mysql alarma_gas -e "DELETE FROM intentos_login"` |
| `https.sh` dice que el dominio no apunta a la instancia | en duckdns.org, revisa la IP y presiona **update ip** |
| Errores del servidor | `sudo tail -n 50 /var/log/apache2/alarma-gas-error.log` |
| "Ese equipo ya está vinculado" al activar | el dueño anterior debe desvincularlo, o el administrador usa **Liberar** |
| No llegan mensajes de Telegram | `sudo systemctl status alarma-gas-bot` y `sudo journalctl -u alarma-gas-bot -n 50`; en Perfil, **Enviar mensaje de prueba** y **Últimos avisos enviados** |
| La llamada no suena | autoriza a @CallMeBot_txtbot en Telegram y revisa que el `@usuario` en Perfil sea el tuyo; la respuesta de CallMeBot aparece en **Últimos avisos enviados** |

## Licencias de terceros

- Chart.js 4.6.1, licencia MIT (`servidor/public/vendor/LICENSE-chartjs.md`).
- qrcode-generator 2.0.4 de Kazuhiko Arase, licencia MIT (`servidor/public/vendor/LICENSE-qrcode.txt`).
- Atkinson Hyperlegible Next, SIL Open Font License (`servidor/public/vendor/fonts/OFL.txt`).
