#!/bin/sh
# Vérifie, teste et fabrique « chat-annoeulan.exe » (dans le dossier au-dessus), servi aux joueurs par
# api/superposer.php du site, qui y ajoute l'adresse du site et l'appareil du joueur.
# Outil d'icône : go install github.com/tc-hib/go-winres@latest
set -e
cd "$(dirname "$0")"
gofmt -l . | grep . && { echo "gofmt à faire"; exit 1; } || true
go vet ./...
GOOS=windows go vet .
go test ./...
"$(go env GOPATH)/bin/go-winres" make --in winres/winres.json --arch amd64
GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -buildvcs=false -ldflags="-H windowsgui -s -w" -o ../chat-annoeulan.exe .
ls -l ../chat-annoeulan.exe
