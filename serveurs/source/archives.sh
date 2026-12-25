#!/bin/sh
# Fabrique les trois archives à donner. Chacune marche seule ; ensemble, elles se trouvent toutes seules.
#   Teeworlds-Web.zip         le jeu dans le navigateur : décompresser, double-cliquer (WAMP inutile)
#   Panneau-LAN.zip           panneau des sites et serveurs de jeux
#   Site-AnnoeuLan-Mods.zip   le site des joueurs (WAMP)
# Usage : archives.sh <dossier teeworlds-web du dépôt teeworlds-annoeulan-version-web> <dossier de sortie>
# Lancer d'abord fabriquer.sh. Le jeu n'est jamais ajouté à ce dépôt.
set -e
[ -s "$1/page/teeworlds.wasm" ] && [ -s "$1/teeworlds_partie.exe" ] || { echo "dossier teeworlds-web introuvable : $1"; exit 1; }
tw=$(cd "$1" && pwd); mkdir -p "$2"; out=$(cd "$2" && pwd)
cd "$(dirname "$0")"; src=$(pwd); cd ../..
cmp lan-admin/disques.php lib/disques.php
t=$(mktemp -d); trap 'rm -rf "$t"' EXIT
dos() { sed 's/\r$//; s/$/\r/' "$1" | sed '1s/^/\xef\xbb\xbf/' > "$2"; }
# seulement les fichiers suivis par git : ni données, ni jeux, ni essais
pack() { d=$1; shift; git ls-files -z -- "$@" | tar -c --null -T - | tar -x -C "$t/$d"; }
mkdir "$t/Teeworlds-Web" "$t/Panneau-LAN" "$t/Site-AnnoeuLan-Mods"

(cd serveurs/source && GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -buildvcs=false -ldflags="-H windowsgui -s -w -X main.edition=teeworlds" -o "$t/Teeworlds-Web/Teeworlds Web.exe" .)
cp -r "$tw" "$t/Teeworlds-Web/teeworlds-web"
cp serveurs/LICENCES.txt "$t/Teeworlds-Web/"

pack Panneau-LAN installer-wamp.bat installer-wamp.ps1 lan-admin serveurs ':!serveurs/source'
pack Site-AnnoeuLan-Mods . ':!serveurs' ':!lan-admin' ':!chat-superpose/source' ':!README.md' ':!versions.sh' ':!.git*' ':!.nojekyll' ':!/*.png'

for d in Teeworlds-Web Panneau-LAN Site-AnnoeuLan-Mods; do
  dos "$src/archives/$d.txt" "$t/$d/LISEZ-MOI.txt"
  rm -f "$out/$d.zip"; (cd "$t" && zip -q -r -X "$out/$d.zip" "$d")
done
ls -l "$out"/Teeworlds-Web.zip "$out"/Panneau-LAN.zip "$out"/Site-AnnoeuLan-Mods.zip
