# Annoeulan

Le même dossier sert deux fois :
- **en ligne** sur GitHub Pages (https://pogoslew-web.github.io/annoeulan-mods/) : catalogue, fiches, actualités ; le chat y est en mode démo et le vote en mode « un seul appareil » ;
- **pendant la LAN** sur un PC serveur avec PHP : tout est en direct pour tous les joueurs (chat, vote et tirage, suggestions, inscriptions aux tournois, administration).

## Lancer le serveur de la LAN

Sans WAMP ni autre serveur web :

1. Copier tout le dossier du site sur le PC serveur (bouton « Code » → « Download ZIP » sur GitHub, puis décompresser).
2. Windows : télécharger PHP sur https://windows.php.net/download/ (version **x64 Non Thread Safe**, fichier .zip) et le décompresser dans un dossier `php` à côté de `lancer-serveur-lan.bat`. Aucune installation ni configuration n'est nécessaire.
3. Double-cliquer sur **`lancer-serveur-lan.bat`**. La fenêtre affiche l'adresse à donner aux joueurs (par exemple `http://169.254.1.10/`). Si Windows demande l'autorisation du pare-feu pour PHP, cocher « Réseaux privés ».
4. Les joueurs (PC et téléphones connectés au même réseau / Wi-Fi) ouvrent cette adresse. Administration : sur le PC serveur uniquement, `http://localhost/annoeulan-mods/admin.php`.
5. Laisser la fenêtre ouverte pendant toute la LAN. Les données (chat, votes, suggestions…) sont dans le dossier `data/`, créé automatiquement.

### Avec WampServer (recommandé)

Apache sert tous les joueurs en même temps : c'est la meilleure option pour une LAN avec beaucoup de monde.

**Installation automatique**

1. Installer WampServer (https://wampserver.aviatechno.net/ ou https://sourceforge.net/projects/wampserver/), le lancer une fois et attendre que l'icône soit verte.
2. Télécharger le site (sur GitHub : « Code » → « Download ZIP ») et le décompresser.
3. Double-cliquer sur **`installer-wamp.bat`** et accepter la demande d'administrateur (si Windows affiche « Windows a protégé votre ordinateur » : « Informations complémentaires » → « Exécuter quand même »).
   Le script copie le site dans `C:\wamp64\www\annoeulan-mods` (en gardant les données déjà présentes), ouvre Apache au réseau local (avec sauvegarde `httpd-vhosts.conf.avant-annoeulan`), autorise le port 80 dans le pare-feu, propose de passer le réseau en « Privé » s'il est « Public », vérifie la configuration, redémarre Apache, teste le site et affiche l'adresse à donner aux joueurs.
4. Pour mettre le site à jour plus tard : télécharger la nouvelle version et relancer `installer-wamp.bat`.

**Installation à la main**

1. Copier le dossier du site dans `C:\wamp64\www\annoeulan-mods` (adresse : `http://IP-du-PC/annoeulan-mods/`).
   Pour l'avoir directement sur `http://IP-du-PC/`, copier plutôt le contenu du dossier dans `C:\wamp64\www\` et renommer le `index.php` de WAMP qui s'y trouve (par exemple en `index-wamp.php`), sinon c'est la page d'accueil de WAMP qui s'affiche.
2. Ouvrir l'accès aux autres appareils : clic gauche sur l'icône WAMP → Apache → `httpd-vhosts.conf`, et dans le bloc `<VirtualHost *:80>` de `localhost`, remplacer `Require local` par `Require all granted`. Enregistrer, puis clic gauche sur l'icône → « Redémarrer les services ».
3. Si Windows demande l'autorisation du pare-feu pour Apache (`httpd.exe`), cocher « Réseaux privés ».
4. Trouver l'adresse IP du PC (`ipconfig` dans une invite de commandes, ligne « Adresse IPv4 ») et la donner aux joueurs. Administration : sur le PC serveur uniquement, `http://localhost/annoeulan-mods/admin.php`.
5. Dans l'administration (Réglages → Adresse du serveur affichée), saisir l'adresse, avec le sous-dossier s'il y en a un (ex. `169.254.1.10/annoeulan-mods`).

PHP 7.4 ou plus (toutes les versions de WAMP 3) ; aucun réglage PHP à changer. Les dossiers `data/` et `lib/` sont protégés par leurs fichiers `.htaccess`.

Linux / macOS : `sh lancer-serveur-lan.sh` (port 8080 par défaut). Un serveur Apache ou Nginx avec PHP 7.4+ fonctionne aussi : il suffit d'y copier le dossier.

Astuce : donner une adresse IP fixe au PC serveur dans la box (bail DHCP réservé) et l'indiquer dans l'administration (Réglages → Adresse du serveur affichée) : c'est elle que le site affiche et vers laquelle pointe le bouton « Tu es à la LAN ? » du chat en ligne.


### Les deux sites sur le même serveur

Ce site de développement (annoeulan-mods) s'installe dans `www\annoeulan-mods`, le site de la LAN (annoeulan-site) dans `www\annoeulan` : les deux cohabitent dans le même WAMP.
- site de la LAN : `http://169.254.1.10/annoeulan/`
- ce site : `http://169.254.1.10/annoeulan-mods/`

Chacun garde ses propres données (chat, votes, inscriptions, code administrateur).


### Panneau du serveur (lan-admin)

L'installateur ajoute un panneau dans `www\lan-admin`, à ouvrir **sur le PC serveur uniquement** : **http://localhost/lan-admin/** (raccourci « Panneau LAN » sur le Bureau).
- liste tous les sites du dossier `www` de WAMP ; **Désactiver / Réactiver** un site (ou tous d'un coup) : les autres PC voient une page « site désactivé » (avec un message au choix), le PC serveur le voit toujours ;
- **site par défaut** : `http://169.254.1.10/` ouvre directement le site choisi sur les autres PC ;
- **appareils connectés** (d'après le journal d'Apache), **sauvegarde des données** d'un site en .zip, **réinitialisation du code admin** d'un site, adresses à donner aux joueurs, infos du serveur ;
- les pages d'administration de chaque site (`admin*.php`, `admin*.html`…) ne s'ouvrent que sur le PC serveur.

Tout passe par un bloc `# >>> lan-admin` en tête des `.htaccess` : Apache le relit à chaque visite, sans redémarrage. Une réinstallation conserve ces réglages.

### Téléchargement des jeux (détection sur les disques)

Le bouton « Télécharger » n'est actif que si le jeu a été **trouvé sur le PC serveur** ; sinon il affiche « Absent du serveur ».
- Dans le panneau **http://localhost/lan-admin/** > *Jeux sur les disques* : coche les disques à parcourir (C:, D:…), ajoute éventuellement des dossiers, puis **Analyser les disques**.
- Chaque jeu est reconnu par le nom d'archive attendu (fiche), sa taille exacte ou son nom (ex. `Halo 2.rar`, `Age.of.Empires.II.HD.v5.8.zip`). Les dossiers Windows, Program Files et WAMP sont ignorés.
- Un jeu mal reconnu : **Retirer** ; un jeu non trouvé : indiquer son fichier à la main (**Associer**). Ces choix sont gardés aux analyses suivantes.
- Les joueurs téléchargent via `telecharger.php` (réseau de la LAN uniquement, reprise possible si le téléchargement est coupé).

## Onglet « Vote » (choisir le prochain jeu pendant une LAN)

- **Sur le serveur de la LAN** : copier `vote.php`, `vote.js` et `vote.css` à côté de `index.php` / `index.html`.
  PHP doit pouvoir écrire dans un dossier `data/` (créé automatiquement) : l'état du vote y est gardé dans `data/vote-state.json.php`.
  Chacun entre son pseudo dans l'onglet Vote ; le nombre de joueurs connectés filtre les jeux compatibles,
  et le tirage au sort comme le vote sont partagés en direct sur tous les appareils.
- **Sans serveur** (GitHub Pages, fichier ouvert en local) : l'onglet passe automatiquement en mode « un seul appareil »
  (nombre de joueurs réglé à la main, vote en se passant l'appareil).

`mobile-nav.js` / `mobile-nav.css` : barre d'onglets en bas de l'écran sur téléphone (accueil et fiches).

## Panneau d'administration (LAN uniquement)

Fichiers à copier sur le serveur LAN (à côté de `index.html`) : `admin.php`, `admin.css`, `site.php`, `content.js`, `content.css`, le dossier `lib/`, ainsi que `vote.php`, `vote.js`, `vote.css`.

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
- Le chat est géré par `chat.php` : messages dans `data/chat.json.php` (200 derniers), anti-flood, pseudos « Organisation » / « admin » réservés. Il n'apparaît pas sur le site en ligne.
- Emojis : bouton 😊 à gauche du champ (avec les derniers utilisés), raccourcis `:)` `:D` `;)` `:P` `<3`… convertis automatiquement ; un message composé seulement d'emojis s'affiche en grand.
- Son de notification (généré par le navigateur, aucun fichier) pour les nouveaux messages quand le chat est fermé ou l'onglet en arrière-plan, son distinct quand on est mentionné avec `@pseudo`. Bouton cloche dans l'en-tête du chat pour le couper ; le titre de l'onglet affiche le nombre de messages non lus.
- Sur le site en ligne (GitHub Pages, sans serveur), le chat fonctionne en **mode démo**, avec un bouton « Tu es à la LAN ? » qui ouvre le site du serveur : messages gardés sur l'appareil et un robot, Annoeu’Bot, qui répond (pour essayer emojis, son et mentions). Pour forcer la démo ailleurs : `index.html?chat=demo`.
- Panneau d'administration, onglet **Chat** : ouvrir ou fermer le chat, écrire en tant qu'organisation, supprimer un message, bloquer un appareil, tout effacer.
