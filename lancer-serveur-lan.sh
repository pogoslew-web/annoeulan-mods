#!/bin/sh
# Annoeu'LAN — serveur de la LAN (Linux / macOS). Usage : sh lancer-serveur-lan.sh [port]
cd "$(dirname "$0")" || exit 1
command -v php >/dev/null 2>&1 || { echo "PHP est introuvable : installe-le (ex. sudo apt install php-cli, ou brew install php)."; exit 1; }
PORT="${1:-8080}"
echo
echo "  Annoeu'LAN — serveur de la LAN démarré. Les joueurs ouvrent :"
for ip in $( (hostname -I 2>/dev/null || ipconfig getifaddr en0 2>/dev/null) ); do
  case "$ip" in *:*) ;; *) echo "     http://$ip:$PORT/";; esac
done
echo "  Administration : la même adresse + /admin.php — Ctrl+C pour arrêter."
echo
# plusieurs processus pour servir tous les joueurs en même temps (Linux/macOS uniquement)
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-8}" exec php -S "0.0.0.0:$PORT" -t . serveur-lan.php
