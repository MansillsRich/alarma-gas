#!/usr/bin/env bash
# =====================================================================
#  telegram.sh - Conecta la plataforma con un bot de Telegram
#
#  Antes de ejecutarlo:
#    1. En Telegram, abre @BotFather, envía /newbot y sigue los pasos
#       (nombre visible y un usuario que termine en "bot").
#    2. BotFather responde con un token como 123456789:AAH...xyz
#
#  Uso (desde /var/www/alarma-gas):
#      sudo bash servidor/telegram.sh 123456789:AAH...xyz
#
#  El script guarda el token en servidor/config.php (que no se sube a
#  GitHub) e instala el servicio "alarma-gas-bot", que envía los avisos,
#  responde los comandos y manda el resumen diario. Arranca solo al
#  encender la instancia y se reinicia si falla.
#
#  Ver lo que hace el bot:   sudo journalctl -u alarma-gas-bot -f
#  Detenerlo:                sudo systemctl stop alarma-gas-bot
# =====================================================================
set -euo pipefail

TOKEN="${1:-}"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONFIG="$REPO_DIR/servidor/config.php"
SERVICIO=/etc/systemd/system/alarma-gas-bot.service
DUENO="${SUDO_USER:-ubuntu}"

paso() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
falla() { printf '\n\033[31mError:\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || falla "Ejecuta el script con sudo:  sudo bash servidor/telegram.sh TOKEN_DEL_BOT"
[ -n "$TOKEN" ] || falla "Falta el token que te dio @BotFather. Ejemplo:  sudo bash servidor/telegram.sh 123456789:AAH...xyz"
echo "$TOKEN" | grep -Eq '^[0-9]{5,15}:[A-Za-z0-9_-]{30,50}$' \
    || falla "Eso no parece un token de bot. Cópialo completo desde el mensaje de @BotFather (números, dos puntos y letras)."
[ -f "$CONFIG" ] || falla "No existe servidor/config.php. Ejecuta primero:  sudo bash servidor/instalar.sh"

# Agrega o reemplaza  define('NOMBRE', 'valor');  en config.php
fijar() {
    local nombre="$1" valor="$2"
    if grep -q "^define('$nombre'" "$CONFIG"; then
        sed -i "s|^define('$nombre'.*|define('$nombre', '$valor');|" "$CONFIG"
    else
        printf "define('%s', '%s');\n" "$nombre" "$valor" >> "$CONFIG"
    fi
}

# ---------------------------------------------------------------------
paso "1/3 Comprobando el token con Telegram"
respuesta="$(curl -s --max-time 15 "https://api.telegram.org/bot${TOKEN}/getMe" || true)"
BOT="$(printf '%s' "$respuesta" | php -r '$r = json_decode(stream_get_contents(STDIN), true); echo ($r["ok"] ?? false) ? $r["result"]["username"] : "";')"
[ -n "$BOT" ] || falla "Telegram rechazó el token (respuesta: ${respuesta:-sin respuesta}). Revisa que esté completo o genera uno nuevo con /token en @BotFather."
echo "Bot encontrado: @$BOT"

# Comandos que Telegram muestra en el menú del bot
curl -s --max-time 15 -X POST "https://api.telegram.org/bot${TOKEN}/setMyCommands" \
    -H 'Content-Type: application/json' \
    -d '{"commands":[{"command":"estado","description":"Estado actual de tus detectores"},{"command":"resumen","description":"Resumen de hoy"},{"command":"ayuda","description":"Lista de comandos"},{"command":"desconectar","description":"Dejar de recibir avisos aqui"}]}' >/dev/null || true

# ---------------------------------------------------------------------
paso "2/3 Guardando la configuración en servidor/config.php"
fijar TELEGRAM_TOKEN "$TOKEN"
fijar TELEGRAM_BOT "$BOT"
# Dirección para los enlaces de los mensajes (si https.sh ya puso un dominio, se respeta)
if ! grep -q "^define('URL_PUBLICA'" "$CONFIG"; then
    IP_PUBLICA="$(curl -s --max-time 5 http://checkip.amazonaws.com || true)"
    if echo "$IP_PUBLICA" | grep -Eq '^[0-9]+(\.[0-9]+){3}$'; then
        fijar URL_PUBLICA "http://$IP_PUBLICA"
    fi
fi
chown "$DUENO":www-data "$CONFIG"
chmod 640 "$CONFIG"
php -l "$CONFIG" >/dev/null || falla "config.php quedó con un error de sintaxis. Revísalo con:  php -l servidor/config.php"
echo "Listo (el token queda solo en esta instancia)."

# ---------------------------------------------------------------------
paso "3/3 Servicio alarma-gas-bot"
cat > "$SERVICIO" <<EOF
[Unit]
Description=Bot de Telegram de la Alarma de Gas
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
systemctl restart alarma-gas-bot
sleep 3
if systemctl is-active --quiet alarma-gas-bot; then
    echo "OK  el servicio está funcionando."
else
    echo "REVISAR  el servicio no arrancó. Mira:  sudo journalctl -u alarma-gas-bot -n 30"
fi

cat <<EOF

=====================================================================
 Bot de Telegram listo: @$BOT
=====================================================================
 Cada persona conecta su Telegram desde la plataforma:
   Perfil > Avisos por Telegram > Conectar Telegram

 Para las llamadas de voz, cada persona autoriza una vez a CallMeBot
 abriendo @CallMeBot_txtbot en Telegram (botón Iniciar) y activa
 "Llamarme cuando se detecte gas" en su Perfil.

 Registro del bot:  sudo journalctl -u alarma-gas-bot -f
=====================================================================
EOF
