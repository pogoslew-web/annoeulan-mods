# Annoeulan

Tout le nécessaire pour une LAN **sans aucune connexion internet** : le site des joueurs, le panneau du serveur et les serveurs de jeux. Un seul dépôt, trois archives indépendantes fabriquées par `serveurs/source/archives.sh` : **Teeworlds-Web**, **Panneau-LAN** et **Site-AnnoeuLan-Mods**. Chacune marche seule ; présentes sur le même PC, elles se trouvent toutes seules. Le même `installer-wamp.bat` n'installe que ce qui est à côté de lui.

| Dossier | Rôle | Installé dans |
|---|---|---|
| racine, `api/`, `lib/`, `js/`, `css/`, `fiches/`, `assets/`, `content/` | le site des joueurs | `C:\wamp64\www\annoeulan-mods` |
| `lan-admin/` | panneau du serveur : sites, téléchargements, modération | `C:\wamp64\www\lan-admin` |
| `serveurs/` | programme « Serveurs AnnoeuLan » : lancer et surveiller les serveurs de jeux (sources dans `serveurs/source/`) | `C:\wamp64\serveurs-annoeulan` |

Le même dossier sert deux fois :
- **en ligne** sur GitHub Pages (https://pogoslew-web.github.io/annoeulan-mods/) : catalogue, fiches, actualités ; le chat y est en mode démo et le vote en mode « un seul appareil » ;
- **pendant la LAN** sur un PC serveur avec PHP : tout est en direct pour tous les joueurs (chat, vote et tirage, suggestions, inscriptions aux tournois, administration).


## Réseau avec serveur DHCP

- Le PC serveur reçoit son adresse du DHCP (ou en a une fixe dans le même réseau) : elle est **détectée automatiquement** partout — adresse affichée sur le site (celle que le joueur utilise déjà, ou celle du PC serveur sur la LAN), installateur, `lancer-serveur-lan.bat`, panneau du serveur (`lan-admin` : « Accès des joueurs » et contrôle « Adresse du réseau DHCP »).
- Les adresses sont classées : réseau privé du DHCP (192.168.x.x, 10.x.x.x, 172.16-31.x.x) d'abord, puis 169.254.x.x (aucune adresse reçue du DHCP), les cartes virtuelles (VirtualBox, Hyper-V, VPN…) en dernier.
- **Câble et Wi-Fi en même temps** : le site et Teeworlds répondent sur le câble du switch et sur le Wi-Fi de la box, détectés tout seuls. Chaque joueur reçoit l'adresse de sa connexion. Dans les deux panneaux, « Câble et Wi-Fi », « Câble seulement » ou « Wi-Fi seulement » s'applique tout de suite au site, à Teeworlds et à la page des parties (pas aux serveurs .exe des autres jeux) ; le PC serveur garde toujours l'accès. Les deux réseaux doivent avoir des plages différentes (par exemple 192.168.50.x pour le switch si la box est en 192.168.1.x) : le panneau prévient sinon. Un Wi-Fi « invité » isole souvent les appareils : prendre le Wi-Fi normal de la box. Rien n'est ouvert à internet.
- **Nom du PC** : `http://NOM-DU-PC/` marche aussi, même si l'adresse change d'une LAN à l'autre (affiché par l'installateur et le panneau).
- Conseil : si le DHCP tourne sur le PC serveur, ce PC garde une adresse fixe hors de la plage distribuée ; sinon, réserver son adresse dans le DHCP (même adresse à chaque LAN).

## Lancer le serveur de la LAN

Sans WAMP ni autre serveur web :

1. Copier tout le dossier du site sur le PC serveur (bouton « Code » → « Download ZIP » sur GitHub, puis décompresser).
2. Windows : télécharger PHP sur https://windows.php.net/download/ (version **x64 Non Thread Safe**, fichier .zip) et le décompresser dans un dossier `php` à côté de `lancer-serveur-lan.bat`. Aucune installation ni configuration n'est nécessaire.
3. Double-cliquer sur **`lancer-serveur-lan.bat`**. La fenêtre affiche l'adresse à donner aux joueurs (par exemple `http://192.168.1.10/`, puis `http://NOM-DU-PC/`). Si Windows demande l'autorisation du pare-feu pour PHP, cocher « Réseaux privés ».
4. Les joueurs (PC et téléphones connectés au même réseau / Wi-Fi) ouvrent cette adresse. Administration : sur le PC serveur uniquement, `http://localhost/annoeulan-mods/admin.php`.
5. Laisser la fenêtre ouverte pendant toute la LAN. Les données (chat, votes, suggestions…) sont dans le dossier `data/`, créé automatiquement.

### Avec WampServer (recommandé)

Apache sert tous les joueurs en même temps : c'est la meilleure option pour une LAN avec beaucoup de monde.

**Installation automatique**

1. Installer WampServer (https://wampserver.aviatechno.net/ ou https://sourceforge.net/projects/wampserver/), le lancer une fois et attendre que l'icône soit verte.
2. Télécharger le site (sur GitHub : « Code » → « Download ZIP ») et le décompresser.
3. Double-cliquer sur **`installer-wamp.bat`** et accepter la demande d'administrateur (si Windows affiche « Windows a protégé votre ordinateur » : « Informations complémentaires » → « Exécuter quand même »).
   Le script copie le site dans `C:\wamp64\www\annoeulan-mods` (en gardant les données déjà présentes), ouvre Apache au réseau local (avec sauvegarde `httpd-vhosts.conf.avant-annoeulan`), autorise le port 80 dans le pare-feu, seulement pour les appareils du réseau local (câble et Wi-Fi, jamais internet), vérifie la configuration, redémarre Apache, teste le site et affiche l'adresse à donner aux joueurs.
4. Pour mettre le site à jour plus tard : télécharger la nouvelle version et relancer `installer-wamp.bat`.

**Un seul installateur pour tout** : il installe ou met à jour ce site, le panneau `lan-admin` et les serveurs de jeux, garde toutes les données, puis affiche les versions installées (fichiers `VERSION`). Les autres sites du dossier `www` ne sont jamais modifiés. Le panneau `lan-admin` n'est jamais remplacé par une version plus ancienne : si celui déjà installé est plus récent (venant de l'autre dépôt), il est gardé tel quel.

**À préparer avant la LAN** (la seule étape qui demande internet, sur n'importe quel PC, puis clé USB) : le programme d'installation de WampServer, ce dépôt, et les zips ou dossiers des jeux. Ensuite, plus rien n'utilise internet.

**Installation à la main**

1. Copier le dossier du site dans `C:\wamp64\www\annoeulan-mods` (adresse : `http://IP-du-PC/annoeulan-mods/`).
   Pour l'avoir directement sur `http://IP-du-PC/`, copier plutôt le contenu du dossier dans `C:\wamp64\www\` et renommer le `index.php` de WAMP qui s'y trouve (par exemple en `index-wamp.php`), sinon c'est la page d'accueil de WAMP qui s'affiche.
2. Ouvrir l'accès aux autres appareils : clic gauche sur l'icône WAMP → Apache → `httpd-vhosts.conf`, et dans le bloc `<VirtualHost *:80>` de `localhost`, remplacer `Require local` par `Require all granted`. Enregistrer, puis clic gauche sur l'icône → « Redémarrer les services ».
3. Si Windows demande l'autorisation du pare-feu pour Apache (`httpd.exe`), cocher « Réseaux privés ».
4. Trouver l'adresse IP du PC (`ipconfig` dans une invite de commandes, ligne « Adresse IPv4 ») et la donner aux joueurs. Administration : sur le PC serveur uniquement, `http://localhost/annoeulan-mods/admin.php`.
5. L'adresse du serveur affichée sur le site est **détectée toute seule** (rien à saisir, même si le DHCP en donne une autre au serveur). Le champ Réglages → Adresse du serveur affichée reste disponible pour imposer une adresse ; une adresse IP que le PC n'a plus est ignorée.

PHP 7.4 ou plus (toutes les versions de WAMP 3) ; aucun réglage PHP à changer. Les dossiers `data/` et `lib/` sont protégés par leurs fichiers `.htaccess`.

Linux / macOS : `sh lancer-serveur-lan.sh` (port 8080 par défaut). Un serveur Apache ou Nginx avec PHP 7.4+ fonctionne aussi : il suffit d'y copier le dossier.

Astuce : donner une adresse IP fixe au PC serveur dans la box (bail DHCP réservé) et l'indiquer dans l'administration (Réglages → Adresse du serveur affichée) : c'est elle que le site affiche et vers laquelle pointe le bouton « Tu es à la LAN ? » du chat en ligne.


### Serveurs de jeux (programme « Serveurs AnnoeuLan »)

L'installateur le copie dans `C:\wamp64\serveurs-annoeulan` (à côté de `www`, jamais servi par Apache) avec le raccourci « Panneau LAN » sur le Bureau : il lance ce programme en arrière-plan et ouvre le Panneau LAN, où les serveurs de jeux ont leur onglet (pas de code à taper sur le PC serveur). Les jeux présents sur les disques du PC serveur sont cherchés tout seuls (au lancement puis toutes les 2 h) ; les autres sont marqués « Jeu à ajouter ».
- **Fournir un jeu** : poser son zip sur un disque, puis page *Jeux* > **Chercher maintenant** > **Préparer**. Le jeu est reconnu à son contenu et décompressé sur place. Un dossier de jeu déjà décompressé est reconnu aussi.
- Une seule page, **Jeux et serveurs** : serveurs en cours (avec l'avancement du lancement), serveurs arrêtés, puis tous les jeux. **Lancer** démarre un serveur avec les réglages habituels, **Régler** ouvre toutes les options du jeu.
- **Jeu absent du PC** : son serveur se crée et se règle quand même (`serveurs/source/attente.go`). Il attend le jeu et s'y relie tout seul dès qu'il est trouvé, ajouté ou décompressé ; si le dossier est déplacé, il suit au démarrage. Le filtre **À ajouter** montre ces jeux, et leur fiche le fichier qu'il faut.
- **Moniteur du PC** en haut à droite de toutes les pages, ici et dans `lan-admin` : le même fichier `moniteur.js` aux deux endroits (`fabriquer.sh` vérifie qu'ils sont égaux).
- **Les serveurs se créent et se lancent depuis le PC serveur** (depuis un autre PC, avec le code : arrêter, console, messages).
- **Message aux joueurs** (page *Serveurs*) : envoyé d'un coup dans toutes les parties en cours, ou affiché en haut de la page des joueurs (Teeworlds l'affiche en grand au milieu de l'écran, les autres jeux dans le chat).
- **Joueurs** : dans l'onglet *Partie en cours* d'un serveur Teeworlds, le menu « Équipe… » passe un joueur dans l'équipe rouge ou bleue, ou en spectateur, sans taper de commande.
- **Changer de mode ou de carte** (Teeworlds) : onglet *Partie en cours* > mode, « Six classes » ou « Jeu de base », carte > **Lancer**. Rien ne redémarre : les joueurs restent dans la partie. La capture du drapeau ne propose que les cartes qui ont des drapeaux.
- **Tuer un joueur** (Teeworlds) : bouton « Tuer » à côté de chaque joueur dans l'onglet *Partie en cours*, et dans le jeu lui-même sur le PC serveur (Échap > Players). Le joueur réapparaît aussitôt, sans perdre de point.
- **Tir allié** (Teeworlds) : case à cocher à la création du serveur, modifiable pendant la partie ; les tirs touchent aussi les coéquipiers dans les modes par équipes.
- **Modèles** (PC serveur) : *Réglages* d'un serveur > « Enregistrer comme modèle » (par exemple « CTF 8 joueurs »). Les modèles sont proposés à la création d'un serveur.
- **Tournois** : dans l'administration du site, l'arbre d'un tournoi propose un modèle pour les matchs ; « ▶ Serveur » sur un match crée et lance son serveur, nommé « Coupe · Demi-finale : A contre B ». Son adresse s'affiche dans l'arbre du site, et il s'arrête tout seul quand le gagnant est désigné.
- **Score lu tout seul** : pendant le match, l'arbre de l'administration se met à jour toutes les 10 s et affiche le score du serveur. À la fin d'une partie de Teeworlds, il propose « Fin de partie : 3 – 1 » avec un bouton **Valider** (score des équipes en CTF ou par équipes, sinon score des joueurs). Les pseudos du jeu doivent ressembler à ceux de l'arbre ; sinon, la saisie reste à la main.
- **File d'attente des téléchargements** : administration > *Réglages*, « Téléchargements de jeux en même temps » (3 par défaut, 0 : sans limite). Au-delà, le joueur voit « tu es 2e » et son téléchargement part tout seul quand une place se libère ; le switch ne sature pas.
- **Durée estimée** : la carte de téléchargement indique la taille et le temps prévu, calculé avec la vitesse réelle des derniers téléchargements de la LAN. Au-delà de 10 Go, le joueur confirme d'abord (place nécessaire sur son disque).
- **Catalogue** : en plus de la recherche, des genres et des modes, filtres par **taille** (moins de 2 Go, 2 à 10 Go, plus de 10 Go) et **Sur le serveur** (jeux prêts à télécharger pendant la LAN).
- **Appareils connectés** (Panneau LAN) : pour chaque PC, son pseudo, le téléchargement en cours (pourcentage, vitesse, temps restant), sa place dans la file d'attente et la partie où il joue (pseudo du site = nom dans le jeu).
- **Créer un serveur** : une page en étapes (Partie, Cartes, Règles, Bots, Options, Serveur, Avancé) avec une aide sous chaque réglage et un résumé à droite. Pour Teeworlds, les cartes sont montrées en images, dessinées depuis les fichiers du jeu (aperçu en grand au survol, gardé en cache). La console liste les **commandes possibles** du jeu (un clic les met dans la ligne).
- **Relié tout seul à `lan-admin`** : l'onglet *Serveurs de jeux* de http://localhost/lan-admin/ montre les parties ouvertes ; les zips trouvés par l'un servent à l'autre.
- Les joueurs voient les parties sur l'accueil du site (bloc « Parties en cours » : `api/serveurs.php`, `js/serveurs.js`), et sur `http://<adresse du serveur>:8090/`. Le bloc n'apparaît que si le programme est lancé.
- Mode d'emploi : [serveurs/LISEZ-MOI.txt](serveurs/LISEZ-MOI.txt). Code et fabrication : [serveurs/source/README.md](serveurs/source/README.md).

### Panneau du serveur (lan-admin)

L'installateur ajoute un panneau dans `www\lan-admin`, à ouvrir **sur le PC serveur uniquement** : **http://localhost/lan-admin/** (raccourci « Panneau LAN » sur le Bureau).
- page **Performances** : processeur (par cœur), mémoire, réseau, disques et programmes les plus gourmands du PC serveur en direct (toutes les 2 s, mesurés par le programme des serveurs de jeux), et **journaux d'erreurs** d'Apache, de PHP et des serveurs de jeux (filtres, compteur d'erreurs non vues dans le menu) ;
- liste tous les sites du dossier `www` de WAMP ; **Désactiver / Réactiver** un site (ou tous d'un coup) : les autres PC voient une page « site désactivé » (message général ou propre à chaque site) qui **se recharge toute seule** dès que le site revient ; le PC serveur le voit toujours ;
- une adresse inconnue (ex. `/annoeulan2`) affiche une page « introuvable » avec les liens vers les sites ouverts ;
- **site par défaut** : `http://<adresse du serveur>/` ouvre directement le site choisi sur les autres PC ;
- **appareils connectés** (d'après le journal d'Apache) avec leur **pseudo** et leur **dernier jeu téléchargé**, **sauvegarde des données** d'un site en .zip, **réinitialisation du code admin** d'un site, adresses à donner aux joueurs, infos du serveur ;
- les pages d'administration de chaque site (`admin*.php`, `admin*.html`…) ne s'ouvrent que sur le PC serveur.

Tout passe par un bloc `# >>> lan-admin` en tête des `.htaccess` : Apache le relit à chaque visite, sans redémarrage. Une réinstallation conserve ces réglages.

### Téléchargement des jeux (détection sur les disques)

Sans le Panneau LAN, le site fait la même recherche lui-même (`api/analyse.php`, administration > *Jeux*). Le code commun est dans `disques.php`, le même fichier dans `lan-admin/` et dans `lib/`.

Le bouton « Télécharger » n'est actif que si le jeu a été **trouvé sur le PC serveur** ; sinon il affiche « Absent du serveur ».
- Dans le panneau **http://localhost/lan-admin/** > onglet *Jeux* : coche les disques à parcourir (C:, D:…), ajoute éventuellement des dossiers, puis **Analyser les disques**.
- Chaque jeu est reconnu par le nom d'archive attendu (fiche), sa taille exacte ou son nom (ex. `Halo 2.rar`, `Age.of.Empires.II.HD.v5.8.zip`). Les dossiers Windows, Program Files et WAMP sont ignorés.
- Un jeu mal reconnu : **Retirer** ; un jeu non trouvé : indiquer son fichier à la main (**Associer**). Ces choix sont gardés aux analyses suivantes.
- Les joueurs téléchargent via `api/telecharger.php` (réseau de la LAN uniquement, reprise possible si le téléchargement est coupé). Le site affiche la **taille réelle** du fichier ; pendant la vérification le bouton indique « Vérification… » ; un jeu absent affiche une note « pas encore sur le serveur, demande à l'orga » ; sur le site en ligne le bouton indique « Disponible pendant la LAN ».
- L'analyse se fait **en arrière-plan par petites étapes** (barre de progression, dossier en cours, bouton Arrêter) : la page reste fluide et aucune limite de temps de PHP n'est atteinte. Le catalogue des jeux est mis en cache et relu seulement quand un `index.html` ou une fiche change.

## Onglet « Vote » (choisir le prochain jeu pendant une LAN)

- **Sur le serveur de la LAN** : `api/vote.php`, `js/vote.js` et `css/vote.css` (installés par `installer-wamp.bat`).
  Par défaut, le vote et le tirage ne proposent que les jeux téléchargeables sur le serveur (case « Inclure les jeux absents du serveur… » pour tout afficher).
  PHP doit pouvoir écrire dans un dossier `data/` (créé automatiquement) : l'état du vote y est gardé dans `data/vote-state.json.php`.
  Chacun utilise son pseudo du site (le même que pour le chat et les commentaires) ; le nombre de joueurs connectés filtre les jeux compatibles,
  et le tirage au sort comme le vote sont partagés en direct sur tous les appareils.
- **Sans serveur** (GitHub Pages, fichier ouvert en local) : l'onglet passe automatiquement en mode « un seul appareil »
  (nombre de joueurs réglé à la main, vote en se passant l'appareil).

`js/mobile-nav.js` / `css/mobile-nav.css` : barre d'onglets en bas de l'écran sur téléphone (accueil et fiches).

## Bouton « Teeworlds » du menu

Il ouvre `/teeworlds/`, le jeu dans le navigateur ouvert par le panneau. Il n'apparaît que si Teeworlds web est installé sur le PC serveur (`www/teeworlds`), jamais sur le site en ligne.

Teeworlds se joue seulement dans le navigateur : la carte et la fiche affichent « Jouer », et aucun zip Teeworlds n'est proposé aux joueurs, ni par le site (`al_web_games()` dans `lib/annoeulan.php`), ni par le panneau (`webOnly()` dans `serveurs/source/partage.go`).

**Adresse et ports** : les joueurs ouvrent `http://<adresse du serveur>/teeworlds`, à ne pas confondre avec l'adresse seule, qui est celle du site. Chaque partie prend un port entre 8304 et 8310 ; un ancien serveur réglé sur un autre port est déplacé tout seul au démarrage.

**Pseudo** : demandé une fois, au choix des jeux, puis donné tout seul aux jeux du navigateur (`js/core.js`, `serveurs/source/lien/index.php`). C'est la seule chose gardée dans le navigateur du joueur.

**Teeworlds web** : Panneau LAN > Serveurs de jeux > « Teeworlds » > Démarrer. Le panneau ouvre lui-même la page du jeu (`serveurs/source/twweb.go`, `pont.go`), les joueurs n'installent rien. Le jeu vient de `Teeworlds-Web.zip` (dépôt `teeworlds-annoeulan-version-web`), décompressé n'importe où sur le PC : le panneau le trouve tout seul. Il est absent de ce dépôt. Cette archive a aussi son propre programme, « Teeworlds Web.exe » : le même code, réduit à ce seul jeu (`-X main.edition=teeworlds`), sans WAMP ni panneau. Sans WAMP, il sert lui-même `http://<adresse>/teeworlds` (`lien.go`). Sans Teeworlds, tout le reste marche.

## Panneau d'administration (LAN uniquement)

Organisation des fichiers (tout est copié par `installer-wamp.bat`) :
- `index.html`, `fiches/`, `chat.html` (chat seul, à superposer au jeu), `admin.php` (administration, PC serveur uniquement) ;
- `css/` (styles), `js/` (scripts : `core.js` identité et appels au serveur, `content.js`, `chat.js`, `comments.js`, `vote.js`, `dl.js`, `mobile-nav.js`) ;
- `api/` (PHP appelé par les pages : `site.php`, `pseudo.php`, `chat.php`, `comments.php`, `fichier.php`, `vote.php`, `telecharger.php`, `superposer.php`, `moderation.php`) ;
- `lib/` (fonctions communes, protégé), `data/` (données, protégé, créé tout seul), `assets/` (images), `content/` (contenu du site en ligne), `lan-admin/` (panneau du serveur), `serveurs/` (serveurs de jeux, jamais copié dans `www`).

- PHP 7.4 ou plus récent, sans base de données. Le dossier `data/` est créé tout seul et doit être accessible en écriture par le serveur web.
- Ouvrir `http://localhost/annoeulan-mods/admin.php` **sur le PC serveur** (l'administration n'est pas accessible depuis les autres PC). **Au premier passage, on choisit le code administrateur** (6 caractères minimum).
- Le panneau refuse toute connexion venant de l'extérieur du réseau local. Après 5 codes faux, l'appareil est bloqué 5 minutes.
- Ce qu'on peut gérer : bandeau d'annonce, actualités, règles, tournois (inscriptions, places, vainqueur), statut et note de chaque jeu (dispo, bientôt, bug, masqué…), votes et tirages (clore, annuler, retirer un joueur, réserver les votes à l'organisateur), IP du serveur, date de la prochaine LAN, sauvegarde/restauration en JSON et journal des actions.
- Code oublié : supprimer `data/admin.json.php` sur le serveur, puis rouvrir `admin.php` pour en choisir un nouveau.
- Sur GitHub Pages, le site reste statique : le lien « Administration » affiche seulement un message.

## Pas d'administration en ligne

Le site en ligne (GitHub Pages) n'a **aucune administration** : comme le chat, tout se gère pendant la LAN, sur le PC serveur (`http://localhost/<dossier>/admin.php`). Le lien « Administration » n'apparaît que sur le PC serveur. Le contenu en ligne (`content/site.json`) reste affiché tel quel.

## Suggestions de jeux

- Pendant la LAN (site servi par le serveur, avec `site.php`), les joueurs proposent des jeux et votent depuis l'accueil : un vote par appareil, que l'on peut retirer ; 3 propositions maximum par appareil et par heure. Les jeux déjà au catalogue et les doublons sont signalés pendant la saisie.
- Sur le site en ligne, le classement est affiché en lecture seule.
- Dans les panneaux d'administration, onglet **Suggestions** : marquer une suggestion « Retenu », « Ajouté au catalogue » ou « Refusé » (masquée du site), ou la supprimer.

## Images

Toutes les images des jeux (bannières, jaquettes, captures) sont hébergées dans le dépôt, dans `assets/img/` (`steam/<appid>/` et `wiki/`). Le site n'a besoin d'aucun accès à Internet pendant la LAN. Les grandes captures sont réduites à 1280 px et les miniatures à 600 px.

## Chat de la LAN

- Sur le réseau de la LAN, un bouton **Chat** apparaît en bas à droite de l'accueil et des fiches (onglet « Chat » dans la barre du bas sur téléphone). Chacun choisit son pseudo (le même que pour le vote) et discute avec les autres joueurs. On peut mentionner quelqu'un avec `@pseudo`.
- Le chat est géré par `api/chat.php` : **salons** (Général, Cherche joueurs, Annonces réservé à l'organisation, et ceux ajoutés dans le panneau), réponses citées, réactions, modification et suppression de ses messages (15 min), signalement, message épinglé, liste des joueurs en ligne, « … écrit », invitations « Qui joue ? » (jeu, nombre de places, bouton « Je joue ! »), anti-flood et mode lent. Il n'apparaît pas sur le site en ligne (mode démo).
- **Superposer le chat au jeu** : bouton « Superposer » dans le chat → fenêtre flottante (Picture-in-Picture quand le navigateur le permet), petite fenêtre séparée, ou fichier `chat-<site>.bat` qui ouvre le chat dans une fenêtre d'Edge/Chrome **toujours au premier plan** au-dessus du jeu (en mode fenêtré ou plein écran fenêtré). Page directe : `chat.html`.
- Emojis : bouton 😊 à gauche du champ (avec les derniers utilisés), raccourcis `:)` `:D` `;)` `:P` `<3`… convertis automatiquement ; un message composé seulement d'emojis s'affiche en grand.
- Son de notification (généré par le navigateur, aucun fichier) pour les nouveaux messages quand le chat est fermé ou l'onglet en arrière-plan, son distinct quand on est mentionné avec `@pseudo`. Bouton cloche dans l'en-tête du chat pour le couper ; le titre de l'onglet affiche le nombre de messages non lus.
- Sur le site en ligne (GitHub Pages, sans serveur), le chat fonctionne en **mode démo**, avec un bouton « Tu es à la LAN ? » qui ouvre le site du serveur : messages gardés sur l'appareil et un robot, Annoeu’Bot, qui répond (pour essayer emojis, son et mentions). Pour forcer la démo ailleurs : `index.html?chat=demo`.
- Panneau d'administration, onglet **Chat** : ouvrir ou fermer le chat, écrire en tant qu'organisation (dans le salon choisi), épingler ou supprimer un message, sourdine de 15 min, tout effacer. La modération complète est dans le panneau du serveur.

## Pseudos

**Un pseudo unique sur tout le serveur** (le même sur tous les sites : chat, vote, tournois, suggestions, commentaires), vérifié par le serveur : deux joueurs ne peuvent pas avoir le même (majuscules, accents et sosies comptent pour pareil), « Organisation », « admin »… sont réservés, 2 à 20 caractères.

**Conservé d'une LAN à l'autre, côté serveur** : le registre des pseudos est dans `C:\wamp64\annoeulan-donnees\pseudos.json.php`, **hors du dossier web** (jamais servi par Apache) et en dehors des sites : il survit aux mises à jour, à la réinstallation ou à la suppression d'un site. Un pseudo protégé par un code est gardé pour toujours (seul un pseudo sans code inutilisé 30 jours est libéré). À la première visite après la mise à jour, les anciens registres de chaque site sont réunis automatiquement. Si ce dossier ne peut pas être créé, le registre va dans `www\lan-admin\data\commun\`. La sauvegarde d'un site (panneau du serveur) inclut ce registre, et l'onglet Serveur du panneau indique où il est et combien de pseudos il contient.

L'appareil est reconnu par un identifiant aléatoire gardé dans le navigateur, commun aux sites du serveur (`api/pseudo.php`) : le joueur retrouve son pseudo automatiquement à chaque LAN.

**Protection contre l'usurpation** : chaque pseudo est protégé par un **code secret** (4 à 32 caractères, gardé chiffré sur le serveur) choisi avec le pseudo. Personne ne peut prendre un pseudo protégé, ni un pseudo qui lui ressemble (`B0b`, `Bob`, `BOOB`, `rnomo`/`momo`…). Sur un autre appareil ou navigateur, le joueur retrouve son pseudo avec **« Récupérer mon pseudo »** et son code (l'ancien appareil le perd) ; 5 codes faux bloquent les essais 15 minutes. Le code est **obligatoire** pour écrire dans le chat, commenter, voter, proposer un jeu ou s'inscrire à un tournoi : un pseudo créé avant les codes ouvre d'office la fenêtre pour en ajouter un (bouton « Protéger » dans le chat). Code oublié : page **Joueurs** de l'administration du site ou partie Modération du panneau du serveur, « Réinitialiser le code secret ».

**Badge du pseudo** en haut à droite de chaque page (accueil et fiches) : pseudo du joueur et 🔒 s'il est protégé ; un clic ouvre la fenêtre pour choisir, changer, protéger ou récupérer son pseudo. Les messages, commentaires et fichiers écrits avant restent modifiables par leur auteur quand il retrouve son pseudo sur un autre appareil (ou après la mise à jour de l'identifiant d'appareil).

## Arbre de tournoi

Dans l'administration, page **Tournois** → « Gérer » : quand les inscriptions sont finies, **Générer les matchs** tire au sort les duels parmi les inscrits (élimination directe ; si le nombre de joueurs n'est pas 2, 4, 8, 16…, certains sont « qualifiés d'office » au premier tour). Un clic sur le nom du gagnant de chaque match le fait passer au tour suivant ; le gagnant de la finale devient automatiquement le **vainqueur du tournoi** (et compte dans le classement général de « Nos LAN »). « annuler » efface un résultat, « Refaire le tirage » recommence, « Supprimer l'arbre » garde les inscriptions. Sur le site, l'onglet Tournois affiche l'arbre (rafraîchi toutes les 8 s pendant un tournoi en cours), le prochain match, et met en avant le pseudo du joueur et son prochain adversaire.

Sur le site, chaque tournoi est une grande carte : bannière du jeu, statut (« En cours » animé), barre de progression des matchs et **arbre visuel** (tours en colonnes reliés par des traits, gagnants en vert, perdants barrés, exemptés en petit, colonne « Vainqueur » dorée). Le joueur voit en haut **son prochain match** (ou s'il est éliminé / a gagné) et le prochain match du tournoi. Le bouton **Plein écran** affiche l'arbre seul, en grand, pour un écran ou un vidéoprojecteur ; il se met à jour tout seul (toutes les 8 s pendant un tournoi en cours). Dans l'administration, le même arbre sert à désigner les gagnants : cliquer sur un joueur le qualifie, « Annuler » défait le résultat. Sous chaque match, on peut aussi **saisir le score** (ex. 2 - 1) : le plus haut score désigne le gagnant (en cas d'égalité, cliquer d'abord sur le gagnant), et le score s'affiche dans l'arbre du site à la place de V / D. Deux cases vides effacent le score. La page Tournois est rangée par étapes : liste (en cours d'abord), Inscrits, Arbre, Vainqueur, puis la suppression à part.

## Chat par-dessus les jeux (programme Windows)

Dans le chat du site, bouton « Superposer au jeu » → **Télécharger « Chat AnnoeuLAN.exe »** : un petit programme Windows (rien à installer, aucune connexion internet) qui affiche le chat **au-dessus du jeu**.

- Les nouveaux messages apparaissent en **bulles** dans un coin de l'écran puis s'effacent ; la souris et le clavier passent à travers, le jeu garde la main.
- **Ctrl+Entrée** : le panneau du chat s'ouvre (historique du salon, joueurs en ligne, « X écrit… ») ; **Entrée** envoie, **Échap** (ou Ctrl+Entrée) rend la main au jeu ; **Tab** change de salon, molette ou Page préc./suiv. pour remonter.
- Mentions `@pseudo` (bleu) et annonces de l'organisation (doré) restent plus longtemps, avec un son ; les autres salons sont comptés dans l'icône près de l'horloge (pastille rouge).
- Clic droit sur l'icône : salon affiché, position (4 coins, 2ᵉ écran), taille, opacité, messages qui s'effacent ou toujours affichés, son, lancement avec Windows. Réglages gardés d'une LAN à l'autre (`%APPDATA%\AnnoeuLAN\chat-superpose.json`).
- **Même pseudo que le navigateur** : le site ajoute au programme téléchargé l'adresse du site et l'identifiant de l'appareil (jamais visibles dans une adresse). Programme copié sur un autre PC : il demande le pseudo et son code secret.
- Jeux en **plein écran exclusif** (beaucoup d'anciens jeux) : aucune fenêtre ne peut s'afficher par-dessus sans s'injecter dans le jeu (ce que le programme ne fait pas : anti-triche, stabilité). Choisir « Fenêtré sans bordure » dans les options vidéo du jeu ; sinon le son et la pastille préviennent, et Ctrl+Entrée ouvre quand même le chat (Windows sort alors le jeu du plein écran le temps d'écrire).
- Windows peut afficher « Windows a protégé votre ordinateur » (programme non signé) : « Informations complémentaires » puis « Exécuter quand même ».
- Code source : `chat-superpose/source/` (Go, sans dépendance) ; `./fabriquer.sh` vérifie, teste et refait `chat-superpose/chat-annoeulan.exe`. L'ancien lanceur `.bat` reste disponible (`api/superposer.php?bat=1`).

## Vitesse

- **Installateur** : active dans WAMP la compression (mod_deflate), les en-têtes de cache (mod_headers) et le cache PHP (OPcache), avec sauvegarde `.avant-annoeulan` de chaque fichier modifié et retour arrière si Apache refuse la configuration.
- **Cache du navigateur** (`.htaccess`) : pages, styles, scripts et réponses compressés ; styles et scripts gardés un an et rechargés seulement quand ils changent (leur adresse porte l'empreinte du contenu : `chat.js?v=06fc4e4d`) ; images gardées 30 jours ; pages toujours vérifiées, donc toujours à jour.
- **Pour le développement** : après toute modification d'un fichier de `css/` ou `js/`, lancer `./versions.sh` pour mettre à jour ces empreintes.
- **Site** : retour sur la page ou ouverture des onglets Vote et Tournois, données relues tout de suite ; fiches préchargées quand la souris s'arrête sur leur lien ; tournois hors de l'écran dessinés seulement à l'approche.

## Rafraîchissement léger

Chaque PC relit l'état du site toutes les 8 à 20 s. Quand rien n'a changé, le serveur répond « rien de neuf » en quelques octets (au lieu de tout renvoyer) et la page ne recalcule rien. La liste des jeux présents sur les disques est gardée 30 s, pour ne pas réinterroger les disques durs à chaque fois (la page Jeux de l'admin lit toujours l'état réel).

## Fichiers déposés : place sur le disque

Panneau du serveur (http://localhost/lan-admin/) → Modération → Commentaires : nombre de fichiers, place utilisée et réservée, espace libre sur le disque, tri « les plus récents / les plus gros » pour supprimer ce qui prend de la place, et bouton **Nettoyer** pour les envois inachevés ou jamais publiés (ceux des commentaires ne sont jamais touchés).

## Chat : purge automatique

Les messages du chat disparaissent tout seuls **après 24 h** : chaque LAN repart d'un chat vide, sans rien faire. Pour garder la conversation d'une soirée, utiliser « Clôturer la LAN » le soir même (fichier texte, voir ci-dessous) ; passé 24 h, seuls les messages restants peuvent être gardés.

## Fin de LAN : onglet « Nos LAN »

Dans l'administration, page **Nos LAN** (ou raccourci « Clôturer la LAN… » du tableau de bord) : en fin de soirée, **Clôturer la LAN** ajoute le bilan de la session à l'onglet « Nos LAN » du site : date, titre, petit mot, joueurs venus, vainqueurs des tournois, jeu choisi au vote et nombre de messages du chat. Case cochée par défaut : le **chat de la soirée** est gardé dans un fichier texte (lisible avec le Bloc-notes, téléchargeable depuis la page Nos LAN de l'admin, jamais visible sur le site) puis vidé pour la LAN suivante. Rien d'autre n'est effacé ; chaque session peut ensuite être modifiée ou retirée. Tant qu'aucune LAN n'est clôturée, l'onglet garde son message d'attente.

L'onglet affiche aussi un **classement général** : victoires en tournoi cumulées d'une LAN à l'autre (podium, nombre de LAN jouées, derniers titres).

Page **Joueurs** de l'administration : recherche (pseudo ou adresse), filtre (en ligne, sans code, protégés) et tri ; le tableau de bord indique le nombre de pseudos et ceux sans code.

## Commentaires et fichiers (fiches des jeux)

En bas de chaque fiche, section **Commentaires** (lien « Commentaires (n) » en haut de la fiche) : astuces, configs, sauvegardes, captures… Réponses, « Utile », modification (15 min) et suppression de ses commentaires, signalement, tri.
- Dépôt de fichiers par glisser-déposer, coller ou bouton (5 par commentaire, 100 Mo chacun, 5 Go au total) : images, vidéos mp4/webm, zip/7z/rar, txt/cfg/ini/log/json/xml, pdf, sauvegardes et cartes de jeux. Envoi par morceaux de 1 Mo avec barre de progression. Les `.exe` et scripts sont refusés.
- Les fichiers sont dans `data/uploads/` (inaccessible directement) et servis par `api/fichier.php` (images affichées, autres fichiers téléchargés).

## Modération (panneau du serveur)

Section **Modération** de http://localhost/lan-admin/ (PC serveur uniquement, protégée par une clé propre au panneau) : pour chaque site, joueurs en ligne, **sourdine** ou **exclusion** temporaire avec raison, levée, renommage ou retrait d'un pseudo, effacement des messages d'un joueur, salons (ajout, suppression, vider), mode lent, mots filtrés, message de l'organisation, épingler / supprimer des messages, commentaires et fichiers (ouvrir / fermer, supprimer, quota), **signalements** des joueurs. Toutes les actions sont notées dans le journal du site.
