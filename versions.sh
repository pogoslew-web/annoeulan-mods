#!/usr/bin/env bash
# Annoeu'LAN — tampon de version des CSS/JS (à lancer avant chaque commit qui touche css/ ou js/).
# Chaque lien « fichier.css?v=… » reçoit l'empreinte du contenu : le navigateur garde le fichier en cache
# longtemps (voir .htaccess) et le recharge dès qu'il change, sans numéro à penser à augmenter.
set -euo pipefail
cd "$(dirname "$0")"
files=$(grep -rlE '\.(css|js)\?v=' --include='*.html' --include='*.php' --include='*.js' . | grep -v '^./\.git/' || true)
for f in css/*.css js/*.js lan-admin/*.js; do
  [ -f "$f" ] || continue
  h=$(md5sum "$f" | cut -c1-8)
  base=$(basename "$f")
  # « css/chat.css?v=10 », « ../css/chat.css?v=10 », « moderation.js?v=2 » : seule l'empreinte change
  printf '%s\n' $files | xargs -r sed -i -E "s#((^|[\"'/])${base//./\\.})\?v=[A-Za-z0-9]+#\1?v=$h#g"
done
echo "Versions mises à jour."
