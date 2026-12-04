#!/usr/bin/env bash
# =====================================================================
#  instalar.sh - Prepara la instancia Lightsail (Ubuntu 22.04 / 24.04)
#
#  Instala y configura: memoria swap, Apache + PHP, MariaDB, EMQX,
#  la base de datos y el sitio del dashboard.
#
#  Uso (desde el repositorio ya clonado en /var/www/alarma-gas):
#      cd /var/www/alarma-gas
#      sudo bash servidor/instalar.sh
#
#  Se puede ejecutar más de una vez: no borra datos ni cambia las claves
#  que ya generó (quedan en /root/alarma-gas-credenciales.txt).
# =====================================================================
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SERVIDOR_DIR="$REPO_DIR/servidor"
PUBLIC_DIR="$SERVIDOR_DIR/public"
CONFIG="$SERVIDOR_DIR/config.php"
CREDENCIALES="/root/alarma-gas-credenciales.txt"
DUENO="${SUDO_USER:-ubuntu}"
DB_NOMBRE="alarma_gas"
DB_USUARIO="alarma_app"

paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
falla() { printf '\n\033[31mError:\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || falla "Ejecuta el script con sudo:  sudo bash servidor/instalar.sh"

case "$REPO_DIR" in
    /home/*) falla "El repositorio está en $REPO_DIR. Apache no puede leer carpetas personales; clónalo en /var/www/alarma-gas (ver README)." ;;
esac

# shellcheck source=/dev/null
. /etc/os-release
if [ "${VERSION_ID:-}" != "22.04" ] && [ "${VERSION_ID:-}" != "24.04" ] && [ "${FORZAR:-0}" != "1" ]; then
    falla "Ubuntu ${VERSION_ID:-desconocido} no está en la lista de EMQX (22.04 o 24.04). Si quieres intentarlo igual: sudo FORZAR=1 bash servidor/instalar.sh"
fi

# ---------------------------------------------------------------------
paso "1/7 Memoria swap (la instancia tiene 1 GB de RAM)"
if swapon --show=NAME --noheadings | grep -q '^/swapfile$'; then
    echo "Ya existe /swapfile activo."
else
    if [ ! -f /swapfile ]; then
        fallocate -l 2G /swapfile
        chmod 600 /swapfile
        mkswap /swapfile
    fi
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    echo "Swap de 2 GB activo."
fi

# ---------------------------------------------------------------------
paso "2/7 Paquetes del sistema (Apache, PHP, MariaDB) y actualizaciones de seguridad"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get upgrade -y -q
apt-get install -y -q apache2 php libapache2-mod-php php-mysql php-mbstring php-cli php-gd mariadb-server curl git openssl

# ---------------------------------------------------------------------
paso "3/7 Broker EMQX"
if command -v emqx >/dev/null 2>&1; then
    echo "EMQX ya está instalado."
else
    curl -s https://packagecloud.io/install/repositories/emqx/emqx-enterprise5/script.deb.sh | bash
    apt-get install -y -q emqx-enterprise
fi
systemctl enable --now emqx
sleep 3
emqx ctl status || echo "EMQX todavía está arrancando; revisa en un minuto con: sudo emqx ctl status"

# ---------------------------------------------------------------------
paso "4/7 Claves de la base de datos y del webhook"
if [ -f "$CREDENCIALES" ]; then
    # shellcheck disable=SC1090
    . "$CREDENCIALES"
    echo "Reutilizando las claves de $CREDENCIALES"
else
    DB_CLAVE="$(openssl rand -hex 24)"
    WEBHOOK_TOKEN="$(openssl rand -hex 24)"
    umask 077
    cat > "$CREDENCIALES" <<EOF
# Claves generadas por instalar.sh el $(date '+%Y-%m-%d %H:%M')
DB_CLAVE=$DB_CLAVE
WEBHOOK_TOKEN=$WEBHOOK_TOKEN
EOF
    umask 022
    echo "Claves nuevas guardadas en $CREDENCIALES (solo root puede leerlas)."
fi

# ---------------------------------------------------------------------
paso "5/7 Base de datos MariaDB"
systemctl enable --now mariadb
mysql <<SQL
CREATE DATABASE IF NOT EXISTS ${DB_NOMBRE} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USUARIO}'@'localhost' IDENTIFIED BY '${DB_CLAVE}';
ALTER USER '${DB_USUARIO}'@'localhost' IDENTIFIED BY '${DB_CLAVE}';
GRANT ALL PRIVILEGES ON ${DB_NOMBRE}.* TO '${DB_USUARIO}'@'localhost';
FLUSH PRIVILEGES;
SQL
echo "Base '${DB_NOMBRE}' y usuario '${DB_USUARIO}' listos."

# ---------------------------------------------------------------------
paso "6/7 Configuración de la aplicación"
chown -R "$DUENO":"$DUENO" "$REPO_DIR"
if [ ! -f "$CONFIG" ]; then
    cp "$SERVIDOR_DIR/config.ejemplo.php" "$CONFIG"
    sed -i "s/define('DB_CLAVE', 'CAMBIA_ESTO');/define('DB_CLAVE', '${DB_CLAVE}');/" "$CONFIG"
    sed -i "s/define('WEBHOOK_TOKEN', 'CAMBIA_ESTO');/define('WEBHOOK_TOKEN', '${WEBHOOK_TOKEN}');/" "$CONFIG"
    echo "Se creó servidor/config.php (no se sube a GitHub)."
else
    echo "servidor/config.php ya existe; no se modificó."
fi
chown "$DUENO":www-data "$CONFIG"
chmod 640 "$CONFIG"

# Fotos de perfil (P16): fuera del repositorio y de public/; solo Apache las lee y escribe
install -d -o www-data -g www-data -m 750 /var/lib/alarma-gas/fotos
# Fotos de celular de hasta 8 MB (se guardan reducidas a 400x400)
for ini_dir in /etc/php/*/apache2/conf.d; do
    printf 'upload_max_filesize = 8M\npost_max_size = 10M\n' > "$ini_dir/99-alarma-gas.ini"
done
php "$SERVIDOR_DIR/migrar.php"

# ---------------------------------------------------------------------
paso "7/7 Sitio web en Apache"
SITIO=/etc/apache2/sites-available/alarma-gas.conf
# Si ya existe no se toca: https.sh le agrega el dominio y la redirección a HTTPS
if [ ! -f "$SITIO" ]; then
    cat > "$SITIO" <<EOF
<VirtualHost *:80>
    DocumentRoot $PUBLIC_DIR

    <Directory $PUBLIC_DIR>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/alarma-gas-error.log
    CustomLog \${APACHE_LOG_DIR}/alarma-gas-access.log combined
</VirtualHost>
EOF
else
    echo "El sitio ya estaba configurado en $SITIO; no se modificó."
fi
echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf
a2enconf -q servername >/dev/null
a2dissite -q 000-default >/dev/null 2>&1 || true
a2ensite -q alarma-gas >/dev/null
apache2ctl configtest
systemctl enable apache2 >/dev/null 2>&1
systemctl reload apache2 || systemctl restart apache2

# ---------------------------------------------------------------------
paso "Verificación"
sleep 1
login="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/login.php || true)"
if [ "$login" = "200" ]; then
    echo "OK  la página de inicio de sesión responde."
else
    echo "REVISAR  login.php devolvió HTTP $login (se esperaba 200). Mira: sudo tail /var/log/apache2/alarma-gas-error.log"
fi
# Un POST vacío con el token correcto debe ser rechazado por datos (422), no por clave (401):
codigo="$(curl -s -o /dev/null -w '%{http_code}' -X POST -H "X-Token: $WEBHOOK_TOKEN" \
    -H 'Content-Type: application/json' -d '{"topic":"alarma-gas/prueba/telemetria","payload":"{}"}' \
    http://127.0.0.1/ingest.php || true)"
if [ "$codigo" = "422" ]; then
    echo "OK  ingest.php acepta el token del webhook."
else
    echo "REVISAR  ingest.php devolvió HTTP $codigo (se esperaba 422)."
fi

IP_PUBLICA="$(curl -s --max-time 5 http://checkip.amazonaws.com || echo 'TU_IP')"

cat <<EOF

=====================================================================
 Instalación terminada
=====================================================================
 Plataforma:         http://$IP_PUBLICA/
 Panel de EMQX:      túnel SSH (ver README) o http://$IP_PUBLICA:18083 solo para tu IP

 Pasos que faltan (ver README):
   1. Cuenta de administrador:  php servidor/crear_admin.php tu@correo.cl
   2. HTTPS gratuito:           sudo bash servidor/https.sh tu-nombre.duckdns.org
   3. En el panel de EMQX, el webhook y la autenticación de equipos con:
        Cabecera X-Token = $WEBHOOK_TOKEN
   4. Avisos por Telegram:      sudo bash servidor/telegram.sh TOKEN_DE_BOTFATHER

 Para volver a ver el token:  sudo cat $CREDENCIALES
=====================================================================
EOF
