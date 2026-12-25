#!/bin/sh
# Vérifie, teste et fabrique « Serveurs AnnoeuLan.exe » (dans le dossier au-dessus).
# « Teeworlds Web.exe », le même code réduit à Teeworlds, est fabriqué par archives.sh.
set -e
cd "$(dirname "$0")"
python3 games/make.py
if command -v php > /dev/null; then for f in ../../lan-admin/index.php lien/index.php; do php -l $f; done; fi
cmp ../../lan-admin/disques.php ../../lib/disques.php
cmp web/moniteur.js ../../lan-admin/moniteur.js
v=$(sed -n 's/^const version = "\(.*\)"$/\1/p' main.go)
grep -qx "version=$v" ../VERSION || { echo "serveurs/VERSION n'indique pas $v"; exit 1; }
go vet ./...
GOOS=windows go vet .
go test ./...
GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -buildvcs=false -ldflags="-H windowsgui -s -w" -o "../Serveurs AnnoeuLan.exe" .
ls -l ../*.exe
