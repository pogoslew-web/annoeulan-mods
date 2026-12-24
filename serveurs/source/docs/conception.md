# Serveurs AnnoeuLan : conception

**But** : pendant la LAN, une seule page web pour lancer, régler, arrêter et surveiller tous les serveurs de jeux.
Fini les dix fenêtres et les fichiers de configuration à la main.

**Pour qui** : l'organisation (code), depuis n'importe quel appareil de la LAN ; les joueurs voient les parties ouvertes.

## Approches étudiées
| Approche | Pour | Contre |
|---|---|---|
| **Un programme unique (Go) sur le PC serveur** (choisi) | rien à installer, garde les serveurs vivants, voit la mémoire et le processeur | un programme de plus à lancer |
| Tout mettre dans le panneau PHP du site | un seul langage | PHP s'arrête après chaque page : ne peut pas surveiller ni relancer |
| Pterodactyl, WindowsGSM… | existent déjà | Linux/Docker obligatoire, ou pas de page web ; très peu des jeux du catalogue |

## Règles
- Une fiche JSON par jeu (`games/`) : ports, réglages, ligne de commande, fichiers, commandes. Ajouter un jeu = ajouter une fiche.
- Un seul dépôt, un seul installateur : `installer-wamp.bat` pose le site, `lan-admin` et ce programme, qui se relie tout seul.
  Le panneau écrit `lan-admin/data/serveurs.json.php` (son port, son dossier de fichiers) ; `lan-admin` lit les parties sur `/api/public`.
- Fichiers : le dossier `telechargements` est proposé aux joueurs. Les jeux sont fournis par l'organisation : un zip est reconnu à son contenu, puis décompressé dans `telechargements/serveurs`.
- 50 jeux du site, plus Teeworlds AnnoeuLan et OpenArena : serveur dédié quand il existe, sinon « hébergé par un joueur » (annoncé sur la page).
- Les parties continuent si le panneau plante ; il les retrouve en redémarrant. Un serveur planté est relancé.
- Réseau local uniquement. Code administrateur choisi sur le PC serveur ; blocage après 5 erreurs.
- Choisir un dossier ou un programme, ouvrir le pare-feu, installer un jeu : seulement sur le PC serveur.
- Aucun accès internet, jamais : un test le vérifie dans le code. Les fichiers du site ne sont jamais modifiés.
- Chaque fiche dit si elle a été testée pour de vrai, ou si elle reste à confirmer sur le PC de la LAN.

## Hors sujet
Hébergement sur internet, comptes multiples, anti-triche, vente de places.
