#!/usr/bin/env bash
# =====================================================================
#  twilio.sh - Configura llamadas telefónicas reales con Twilio Voice
#
#  Guarda TWILIO_SID, TWILIO_TOKEN y TWILIO_DESDE en servidor/config.php
#  (que está en .gitignore y nunca se sube a GitHub) y reinicia el
#  servicio en segundo plano "alarma-gas-bot".
#
#  Uso en la instancia (desde /var/www/alarma-gas):
#      sudo bash servidor/twilio.sh 'ACxxxx...' 'TU_AUTH_TOKEN' '+15551234567'
# =====================================================================
set -euo pipefail

SID="${1:-}"
TOKEN="${2:-}"
DESDE="${3:-}"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONFIG="$REPO_DIR/servidor/config.php"
SERVICIO=/etc/systemd/system/alarma-gas-bot.service
DUENO="${SUDO_USER:-ubuntu}"

paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
falla() { printf '\n\033[31mError:\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || falla "Ejecuta el script con sudo:  sudo bash servidor/twilio.sh AC... AUTH_TOKEN +1..."
[ -n "$SID" ] && [ -n "$TOKEN" ] && [ -n "$DESDE" ] \
    || falla "Uso:  sudo bash servidor/twilio.sh TWILIO_SID TWILIO_TOKEN '+1...'"

echo "$SID" | grep -Eq '^AC[A-Fa-f0-9]{32}$' \
    || falla "El Account SID debe empezar con AC seguido de 32 caracteres hexadecimales."
echo "$TOKEN" | grep -Eq '^[A-Za-z0-9]{20,64}$' \
    || falla "El Auth Token no tiene un formato válido."
DESDE_LIMPIO="$(printf '%s' "$DESDE" | tr -d ' ()-')"
echo "$DESDE_LIMPIO" | grep -Eq '^\+[1-9][0-9]{7,14}$' \
    || falla "El número TWILIO_DESDE debe estar en formato E.164 (por ejemplo +15551234567)."
[ -f "$CONFIG" ] || falla "No existe servidor/config.php. Ejecuta primero:  sudo bash servidor/instalar.sh"

fijar() {
    local nombre="$1" valor="$2"
    if grep -q "^define('$nombre'" "$CONFIG"; then
        sed -i "s|^define('$nombre'.*|define('$nombre', '$valor');|" "$CONFIG"
    else
        printf "define('%s', '%s');\n" "$nombre" "$valor" >> "$CONFIG"
    fi
}

# ---------------------------------------------------------------------
paso "1/3 Verificando credenciales con la API de Twilio"
respuesta="$(curl -s --max-time 15 -u "${SID}:${TOKEN}" "https://api.twilio.com/2010-04-01/Accounts/${SID}.json" || true)"
ESTADO="$(printf '%s' "$respuesta" | php -r '$r = json_decode(stream_get_contents(STDIN), true); echo $r["status"] ?? "";')"
[ "$ESTADO" = "active" ] || falla "Twilio rechazó las credenciales o la cuenta no está activa (respuesta: ${respuesta:-sin respuesta})."
echo "Cuenta Twilio verificada (estado: $ESTADO, número saliente: $DESDE_LIMPIO)."

# ---------------------------------------------------------------------
paso "2/3 Guardando configuración en servidor/config.php"
fijar TWILIO_SID "$SID"
fijar TWILIO_TOKEN "$TOKEN"
fijar TWILIO_DESDE "$DESDE_LIMPIO"
chown "$DUENO":www-data "$CONFIG"
chmod 640 "$CONFIG"
php -l "$CONFIG" >/dev/null || falla "config.php quedó con un error de sintaxis. Revísalo con:  php -l servidor/config.php"
echo "Listo (las claves quedan solo en esta instancia)."

# ---------------------------------------------------------------------
paso "3/3 Servicio alarma-gas-bot"
if [ ! -f "$SERVICIO" ]; then
    cat > "$SERVICIO" <<EOF
[Unit]
Description=Bot de avisos y llamadas de la Alarma de Gas
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
User=$DUENO
WorkingDirectory=$REPO_DIR
ExecStart=/usr/bin/php $REPO_DIR/servidor/bot.php
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
    systemctl enable alarma-gas-bot >/dev/null 2>&1
fi

systemctl restart alarma-gas-bot
sleep 2
if systemctl is-active --quiet alarma-gas-bot; then
    echo "OK  el servicio alarma-gas-bot está funcionando con Twilio activo."
else
    echo "REVISAR  el servicio no arrancó. Mira:  sudo journalctl -u alarma-gas-bot -n 30"
fi

cat <<EOF

=====================================================================
 Llamadas Twilio listas desde $DESDE_LIMPIO
=====================================================================
 En la plataforma web:
   1. Entra a Perfil > Tus datos y verifica tu teléfono (+56 9 ...).
   2. Activa "Llamarme por teléfono cuando se detecte gas" y guarda.
   3. Usa el botón "Probar la llamada" para comprobar el audio.

 Nota para cuentas Trial de Twilio:
   Cada teléfono destino debe estar verificado en:
   Twilio Console > Phone Numbers > Manage > Verified Caller IDs
=====================================================================
EOF
