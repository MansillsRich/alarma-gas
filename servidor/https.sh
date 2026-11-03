#!/usr/bin/env bash
# =====================================================================
#  https.sh - Activa HTTPS gratuito con Let's Encrypt
#
#  Antes de ejecutarlo:
#    1. Crea un subdominio gratis en https://www.duckdns.org (entra con
#       GitHub o Google) y apúntalo a la IP de la instancia (18.117.23.5).
#    2. En Lightsail, pestaña Networking, agrega la regla HTTPS (TCP 443).
#
#  Uso (desde /var/www/alarma-gas):
#      sudo bash servidor/https.sh alarmagas-uct.duckdns.org [tu@correo.cl]
#
#  El correo es opcional: Let's Encrypt lo usa solo para avisar si el
#  certificado no se pudo renovar. La renovación es automática.
# =====================================================================
set -euo pipefail

DOMINIO="${1:-}"
CORREO="${2:-}"
SITIO=/etc/apache2/sites-available/alarma-gas.conf
CONFIG="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/config.php"

paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
falla() { printf '\n\033[31mError:\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || falla "Ejecuta el script con sudo:  sudo bash servidor/https.sh tu-nombre.duckdns.org"
[ -n "$DOMINIO" ] || falla "Falta el dominio. Ejemplo:  sudo bash servidor/https.sh alarmagas-uct.duckdns.org"
echo "$DOMINIO" | grep -Eq '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$' \
    || falla "\"$DOMINIO\" no parece un dominio válido (usa minúsculas, sin http:// ni barras)."
[ -f "$SITIO" ] || falla "No existe $SITIO. Ejecuta primero:  sudo bash servidor/instalar.sh"

# ---------------------------------------------------------------------
paso "1/4 El dominio debe apuntar a esta instancia"
IP_PUBLICA="$(curl -s --max-time 5 http://checkip.amazonaws.com || true)"
IP_DOMINIO="$(getent ahostsv4 "$DOMINIO" | awk 'NR==1 {print $1}' || true)"
echo "IP de la instancia: ${IP_PUBLICA:-desconocida}"
echo "IP del dominio:     ${IP_DOMINIO:-no resuelve}"
if [ -z "$IP_DOMINIO" ] || [ "$IP_DOMINIO" != "$IP_PUBLICA" ]; then
    falla "El dominio no apunta a esta instancia. En duckdns.org escribe ${IP_PUBLICA:-la IP} en el campo \"current ip\", presiona \"update ip\", espera un minuto y vuelve a intentarlo."
fi

# ---------------------------------------------------------------------
paso "2/4 Certbot (cliente gratuito de Let's Encrypt)"
export DEBIAN_FRONTEND=noninteractive
apt-get install -y -q certbot python3-certbot-apache

# ---------------------------------------------------------------------
paso "3/4 Nombre del sitio en Apache"
if grep -q "^\s*ServerName " "$SITIO"; then
    sed -i "s/^\(\s*\)ServerName .*/\1ServerName $DOMINIO/" "$SITIO"
else
    sed -i "s/^<VirtualHost \*:80>/<VirtualHost *:80>\n    ServerName $DOMINIO/" "$SITIO"
fi
apache2ctl configtest
systemctl reload apache2

# ---------------------------------------------------------------------
paso "4/4 Certificado y redirección de HTTP a HTTPS"
if [ -n "$CORREO" ]; then
    CUENTA=(-m "$CORREO")
else
    CUENTA=(--register-unsafely-without-email)
fi
certbot --apache -d "$DOMINIO" --non-interactive --agree-tos "${CUENTA[@]}" --redirect

# Los enlaces de los avisos de Telegram y de las etiquetas QR usan el dominio
if [ -f "$CONFIG" ]; then
    if grep -q "^define('URL_PUBLICA'" "$CONFIG"; then
        sed -i "s|^define('URL_PUBLICA'.*|define('URL_PUBLICA', 'https://$DOMINIO');|" "$CONFIG"
    else
        printf "define('URL_PUBLICA', 'https://%s');\n" "$DOMINIO" >> "$CONFIG"
    fi
    if systemctl is-active --quiet alarma-gas-bot 2>/dev/null; then
        systemctl restart alarma-gas-bot
    fi
fi

# ---------------------------------------------------------------------
paso "Verificación"
codigo="$(curl -s -o /dev/null -w '%{http_code}' "https://$DOMINIO/login.php" || true)"
if [ "$codigo" = "200" ]; then
    echo "OK  https://$DOMINIO responde con certificado válido."
else
    echo "REVISAR  https://$DOMINIO/login.php devolvió HTTP $codigo. ¿Está abierta la regla HTTPS (443) en Lightsail?"
fi

# El webhook de EMQX entra por http://127.0.0.1 y no debe ser redirigido
codigo="$(curl -s -o /dev/null -w '%{http_code}' -X POST http://127.0.0.1/ingest.php || true)"
if [ "$codigo" = "401" ]; then
    echo "OK  el webhook local de EMQX sigue funcionando por HTTP."
else
    echo "REVISAR  http://127.0.0.1/ingest.php devolvió HTTP $codigo (se esperaba 401)."
fi

if certbot renew --dry-run >/dev/null 2>&1; then
    echo "OK  la renovación automática del certificado funciona."
else
    echo "REVISAR  la prueba de renovación falló: sudo certbot renew --dry-run"
fi

cat <<EOF

=====================================================================
 HTTPS activo
=====================================================================
 Plataforma:  https://$DOMINIO/
 Las visitas a http:// se redirigen solas a https://.
 Si ya imprimiste etiquetas QR con la IP, siguen funcionando; las
 nuevas usarán el dominio.
 El certificado se renueva solo antes de vencer (cada 90 días).
=====================================================================
EOF
