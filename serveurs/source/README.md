# Serveurs AnnoeuLan

Une page web pour lancer, régler, arrêter et surveiller les serveurs de jeux de la LAN.
Un seul programme Windows, qui n'utilise jamais internet.
Il se relie au panneau LAN du site (`lan-admin/`, à la racine du dépôt).

- Utilisation : [LISEZ-MOI.txt](../LISEZ-MOI.txt)
- Choix de conception : [docs/conception.md](docs/conception.md)
- Ajouter un jeu : [AJOUTER-UN-JEU.txt](../AJOUTER-UN-JEU.txt)

| Fichier | Rôle |
|---|---|
| `games/make.py` → `games/jeux.json` | les fiches des jeux |
| `games.go` | lecture des fiches, cartes, fichiers de configuration |
| `manager.go`, `proc_*.go` | démarrage, arrêt, relance, commandes |
| `query/` | interrogation des serveurs et consoles à distance |
| `monitor.go` | mesures, alertes, journal |
| `web.go`, `local.go` | page web, sécurité, actions réservées au PC serveur |
| `partage.go` | fichiers proposés aux joueurs, serveurs préparés à partir des zips |
| `site.go` | liaison avec le panneau LAN du site |
| `twweb.go`, `pont.go` | Teeworlds dans le navigateur |
| `lien.go`, `lien/index.php` | l'adresse des joueurs `/teeworlds`, avec ou sans WAMP |
| `web/` | l'interface |
| `archives.sh`, `archives/` | les trois archives à donner et leurs modes d'emploi |

## Fabriquer
```
./fabriquer.sh
```
Vérifie, teste et crée `serveurs/Serveurs AnnoeuLan.exe`. Les composants Go doivent déjà être sur le PC.
