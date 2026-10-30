# Alarma de gas con corte automático y monitoreo remoto

Proyecto de Programación Robótica (TINF1121V), Universidad Católica de Temuco.
Equipo: Jorge Mendoza, Pedro Huaiquiche y Richard Mansilla.

Una ESP32 con un sensor MQ-2 detecta gas en la cocina. Si supera el umbral, un
servomotor cierra la llave de paso y el dashboard web muestra **PELIGRO** a los
familiares, junto con temperatura y humedad del DHT22.

```
ESP32 + sensores ──MQTT──▶ EMQX ──webhook──▶ ingest.php ──▶ MariaDB ◀── api.php ◀── dashboard (navegador)
                           └──────────────── instancia Lightsail (Ubuntu) ────────────────┘
```

- La ESP32 publica un JSON cada 2 s (y al instante si cambia el estado) en `alarma-gas/<equipo>/telemetria`.
- EMQX reenvía cada mensaje a `ingest.php`, que lo valida y lo guarda.
- El dashboard consulta `api.php` cada 2 s: la alerta aparece en menos de 5 s, como pide la ficha.
- El corte de gas ocurre en la placa y no depende de la red: funciona aunque se caiga el WiFi o el servidor.

## Estructura del repositorio

```
esp32/alarma_gas/
    alarma_gas.ino        firmware (Arduino IDE)
    config.ejemplo.h      plantilla de claves y pines -> se copia como config.h (no se sube)
servidor/
    instalar.sh           prepara la instancia desde cero (una vez)
    actualizar.sh         git pull + actualización de la base de datos
    base_datos.sql        tablas: lecturas y eventos
    migrar.php            aplica base_datos.sql
    funciones.php         conexión a la base de datos y validaciones
    config.ejemplo.php    plantilla -> instalar.sh crea config.php (no se sube)
    public/               lo único que Apache publica
        index.php         dashboard
        api.php           datos para el dashboard (JSON)
        ingest.php        recibe los mensajes desde EMQX
        css/ js/ vendor/  estilos, lógica del dashboard, Chart.js y la fuente
herramientas/
    simular_esp32.py      simula la placa para probar sin hardware
```

Los archivos con claves (`config.h` y `config.php`) están en `.gitignore`.
Cada integrante tiene su `config.h` y la instancia tiene su `config.php`.

---

## 1. Subir el proyecto a GitHub (desde el Mac, una vez)

La carpeta ya viene con un primer commit. Con la CLI de GitHub es un solo comando:

```bash
brew install gh          # si no la tienes
gh auth login            # GitHub.com > SSH o HTTPS > iniciar sesión en el navegador
cd alarma-gas
gh repo create alarma-gas --private --source . --remote origin --push
```

Luego, en GitHub: **Settings > Collaborators > Add people** para sumar a Jorge y Pedro.
Cada uno clona el repositorio y crea su `config.h` (ver paso 4).

## 2. Preparar la instancia (una vez)

### 2.1 Firewall de Lightsail

En la instancia, pestaña **Networking > IPv4 Firewall**, deja estas reglas:

| Aplicación | Puerto | Para qué | Restricción |
|---|---|---|---|
| SSH | 22 | tu terminal | ya viene |
| HTTP | 80 | dashboard | ya viene |
| Custom TCP | 1883 | MQTT de la ESP32 | abierto (protegido con usuario y clave) |
| Custom TCP | 18083 | panel de EMQX | **solo tu IP** (`curl ifconfig.me` en el Mac) |

### 2.2 Llave de despliegue y clonación

La instancia necesita permiso de **solo lectura** al repositorio privado para hacer `git pull`.
Conéctate por SSH y ejecuta:

```bash
ssh-keygen -t ed25519 -C "lightsail-alarma-gas" -f ~/.ssh/github_alarma_gas -N ""
cat ~/.ssh/github_alarma_gas.pub
```

Copia la línea que aparece y pégala en GitHub: repositorio **Settings > Deploy keys > Add deploy key**
(deja sin marcar *Allow write access*). Después:

```bash
cat >> ~/.ssh/config <<'EOF'
Host github.com
    IdentityFile ~/.ssh/github_alarma_gas
    IdentitiesOnly yes
EOF
chmod 600 ~/.ssh/config
ssh -T git@github.com          # escribe "yes" la primera vez; debe saludar al repositorio

sudo mkdir -p /var/www/alarma-gas
sudo chown ubuntu:ubuntu /var/www/alarma-gas
git clone git@github.com:TU_USUARIO/alarma-gas.git /var/www/alarma-gas
```

Clónalo en `/var/www/alarma-gas` (no en tu carpeta personal: Apache no puede leer `/home/ubuntu`).

### 2.3 Instalación

```bash
cd /var/www/alarma-gas
sudo bash servidor/instalar.sh
```

El script instala swap de 2 GB, Apache, PHP, MariaDB y EMQX, crea la base de datos,
genera las claves y deja el dashboard en `http://18.117.23.5/`. Al final muestra el
**token del webhook**; si lo pierdes: `sudo cat /root/alarma-gas-credenciales.txt`.
Se puede volver a ejecutar sin perder datos.

### 2.4 Configurar EMQX (panel web)

Abre `http://18.117.23.5:18083`. La primera vez el usuario es `admin` y la clave `public`;
el panel te obliga a cambiarla.

1. **Usuarios MQTT.** *Access Control > Authentication > Create*: elige *Password-Based* y
   *Built-in Database*, deja los valores por defecto y créalo. En **Users** agrega:
   - `esp32_01`, para la placa
   - `tester`, para el simulador y para MQTTX

   Sin este paso EMQX acepta clientes sin clave.
2. **Webhook hacia la plataforma.** *Integration > Webhooks > Create Webhook*:
   - Nombre: `guardar_lecturas`
   - Disparador: solo mensajes publicados, con el filtro de tópico `alarma-gas/+/telemetria`
   - Método `POST`, URL `http://127.0.0.1/ingest.php`
   - Cabecera: `X-Token` con el token que mostró `instalar.sh`
   - Usa el botón **Test** junto a la URL y guarda.

Los nombres exactos de los menús pueden variar un poco entre versiones de EMQX.

## 3. Probar sin la placa

Desde el Mac (o la instancia):

```bash
pip3 install paho-mqtt
python3 herramientas/simular_esp32.py --usuario tester --clave CLAVE_DE_TESTER
```

Abre `http://18.117.23.5/`. Verás el ciclo completo: calentamiento, normal, PELIGRO con la
llave cerrada, llave cerrada a la espera del rearme, y vuelta a la normalidad. Si el
dashboard sigue en "Esperando la primera lectura", revisa la sección 6.

## 4. Cargar el firmware en la ESP32

1. En Arduino IDE instala las bibliotecas **PubSubClient** (Nick O'Leary),
   **DHT sensor library** (Adafruit, acepta instalar *Adafruit Unified Sensor*) y **ESP32Servo**.
2. En `esp32/alarma_gas/` copia `config.ejemplo.h` como `config.h` y completa la clave del
   WiFi y la de `esp32_01`. Si falta este archivo, el IDE muestra un error que lo explica.
3. Conexiones (según la ficha):

   | Componente | Pin ESP32 | Alimentación |
   |---|---|---|
   | MQ-2, salida AO | GPIO36 (VP) | 5V y GND |
   | DHT22, datos | GPIO4 | 3.3V y GND |
   | Servomotor, señal | GPIO18 | 5V y GND |
   | Rearme | botón BOOT de la placa | - |

   **Importante:** el MQ-2 alimentado con 5V entrega hasta 5V en AO y la ESP32 admite 3.3V.
   Usa un divisor de voltaje: AO → 10 kΩ → GPIO36 → 20 kΩ → GND.
   El servo puede provocar reinicios por caídas de voltaje: idealmente aliméntalo con una
   fuente de 5V aparte (o un condensador de 470 µF en su alimentación) y une las tierras.
4. Sube el código y abre el monitor serie a 115200 baudios. Deberías ver
   `WiFi conectado`, `Conectando a EMQX... conectado.` y una línea `Enviado: {...}` cada 2 s.
5. **Calibra el umbral.** Anota el valor de `gas` en aire limpio (tras el calentamiento) y con
   el gas del encendedor cerca. Pon `GAS_UMBRAL` entre ambos en `config.h`.

Comportamiento de seguridad:
- Al superar el umbral, la llave se cierra y queda cerrada aunque el gas baje.
- Para abrirla, con el gas ya normal, mantén presionado **BOOT** 1 segundo.
- Si se corta la luz con la llave cerrada, sigue cerrada al volver (el estado se guarda en la memoria de la placa).
- Durante los primeros 30 s el MQ-2 se calienta y no dispara la alarma.

## 5. Flujo de trabajo diario

```bash
# En el Mac
git pull                                  # trae lo que subieron los demás
# ...editar código...
git add -A
git commit -m "Describe el cambio"
git push

# En la instancia
cd /var/www/alarma-gas
bash servidor/actualizar.sh               # sin sudo
```

`actualizar.sh` hace `git pull` y actualiza las tablas; los cambios de PHP, CSS y JS quedan
activos al instante. Los cambios del firmware se cargan a la placa desde el Arduino IDE.
No edites archivos directamente en la instancia: el script lo detecta y te avisa.

Si cambian la estructura de las tablas, agreguen las sentencias al final de
`servidor/base_datos.sql` (por ejemplo `ALTER TABLE ... ADD COLUMN IF NOT EXISTS ...`).

**Opcional, ver el dashboard en el Mac:** con PHP y MariaDB instalados (`brew install php mariadb`),
crea la base y el usuario, copia `servidor/config.ejemplo.php` como `servidor/config.php`, ejecuta
`php servidor/migrar.php` y luego `php -S localhost:8000 -t servidor/public`.

## 6. Solución de problemas

| Síntoma | Qué revisar |
|---|---|
| Serie: `falló (-2: no se pudo abrir la conexión...)` | IP en `config.h` y puerto 1883 abierto en Lightsail |
| Serie: `falló (4...)` o `(5...)` | usuario y clave de `esp32_01` en EMQX |
| `DHT22 sin lectura válida` | cable de datos en GPIO4 y alimentación 3.3V |
| Dashboard en "Esperando la primera lectura" | en EMQX, *Clients* debe mostrar al equipo conectado; revisa el webhook y su token |
| Webhook devuelve 401 | el `X-Token` no coincide con `sudo cat /root/alarma-gas-credenciales.txt` |
| Errores del servidor | `sudo tail -n 50 /var/log/apache2/alarma-gas-error.log` |
| EMQX no responde | `sudo emqx ctl status` y `sudo systemctl restart emqx` |
| El gas marca alto apenas enciende | es el calentamiento del MQ-2; revisa también el divisor de voltaje |

## Seguridad

- Nunca subas tokens ni claves al repositorio: van en `config.h` y `config.php`, que Git ignora.
- `ingest.php` solo acepta datos desde la propia instancia y con el token del webhook.
- El panel de EMQX (18083) debe quedar abierto solo para tu IP.
- El dashboard es público para quien conozca la IP. Un inicio de sesión queda como mejora futura.

## Licencias de terceros

- Chart.js 4.6.1, licencia MIT (`servidor/public/vendor/LICENSE-chartjs.md`).
- Atkinson Hyperlegible Next, SIL Open Font License (`servidor/public/vendor/fonts/OFL.txt`).
