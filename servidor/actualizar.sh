#!/usr/bin/env bash
# =====================================================================
#  actualizar.sh - Trae los últimos cambios desde GitHub a la instancia
#
#  Uso (sin sudo):
#      cd /var/www/alarma-gas
#      bash servidor/actualizar.sh
#
#  Los cambios en PHP, CSS y JS quedan activos al instante (no hay que
#  reiniciar Apache). Si cambiaron las tablas, migrar.php las actualiza.
#  Si el bot de Telegram está instalado, se reinicia para cargar el código nuevo.
# =====================================================================
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [ "$(id -u)" -eq 0 ]; then
    echo "Ejecútalo sin sudo (como el usuario ubuntu):  bash servidor/actualizar.sh" >&2
    exit 1
fi

cd "$REPO_DIR"

# El código se edita en el Mac y llega por GitHub. Si alguien lo modificó
# directo en la instancia, git no puede actualizar y es mejor avisar claro.
cambios_locales="$(git status --porcelain --untracked-files=no)"
if [ -n "$cambios_locales" ]; then
    echo "Hay archivos modificados directamente en la instancia:" >&2
    echo "$cambios_locales" >&2
    echo >&2
    echo "Haz esos cambios en tu Mac y súbelos a GitHub. Para descartar los de la instancia:" >&2
    echo "    git checkout -- .   y vuelve a ejecutar este script." >&2
    exit 1
fi

echo "==> Trayendo cambios de GitHub"
git pull --ff-only

echo "==> Actualizando la base de datos"
php servidor/migrar.php

if systemctl is-enabled --quiet alarma-gas-bot 2>/dev/null; then
    echo "==> Reiniciando el bot de Telegram"
    sudo systemctl restart alarma-gas-bot
fi

echo "==> Listo. Último cambio:"
git log -1 --pretty='    %h  %s  (%an, %ar)'
