# Passage en production : une machine virtuelle dédiée sur le serveur de la baie

Notes du 2026-11-16, complétées le 2026-11-19 avec les réponses de l'équipe technique (section 10). Elles remplacent celles du 2026-11-13, qui prévoyaient de faire tourner le pack portable Windows sur un PC ou directement sur le serveur.

## 1. En résumé

- **Gestion Stock est un site web interne**, pas un logiciel à installer sur chaque poste. Un seul serveur le fait tourner, et les collègues l'ouvrent dans leur navigateur (Edge, Firefox, Chrome) avec une adresse du type `http://stock.<domaine>.local`.
- **Ce site ne doit jamais être accessible depuis Internet**, ni aller chercher quoi que ce soit sur Internet. Il fonctionne déjà entièrement hors-ligne : les polices et les scripts sont embarqués dans l'application.
- **Cible de production : une machine virtuelle (VM) dédiée**, créée dans Hyper-V sur le serveur Dell R450 de la baie, à côté des VM existantes (Domaine, Messagerie, Compta, Seafile…).
- **Le pack portable Windows (`deploy/windows/`) reste l'outil de démonstration** sur un PC de test. Il n'est pas prévu pour la production.
- **On procède en deux temps** (décidé avec l'équipe technique) :
  1. **VM de test** : une VM Ubuntu Server (22.04 au départ) dans Hyper-V, sur un PC Windows de l'équipe (Intel Core i3, 16 Go). On y installe et valide l'application avec les scripts de `deploy/vm/` ;
  2. **VM de production** : une fois l'application validée, la VM de test est déplacée (export / import Hyper-V) ou réinstallée sur le Dell R450 (2 vCPU, 4 Go de RAM, 20 Go de disque), avec l'adresse IP, le nom et les accès définis avec le prestataire qui gère le serveur. Procédure : `deploy/vm/LISEZMOI.md`, section 7.

## 2. Pourquoi une VM sur le Dell R450

| | PC de bureau | VM dédiée sur le R450 |
|---|---|---|
| Disponibilité | S'arrête si quelqu'un éteint le PC ou ferme sa session | Tourne en permanence dans la baie |
| Coupure de courant | Arrêt brutal, risque pour la base | Protégée par l'onduleur Eaton de la baie |
| Accès depuis les autres bâtiments | Possible | Les bâtiments Label et COUPE arrivent déjà en fibre sur le switch S21, comme pour les autres VM |
| Isolement | Mélangé à l'usage bureautique | VM à part : un problème sur le site ne touche ni la Compta ni la Messagerie, et inversement |
| Sauvegardes | À la main | Copie automatique sur le NAS QNAP, plus les sauvegardes de VM d'Hyper-V |
| Administration | Sur place, devant le PC | À distance, comme les autres VM |

Une VM ressemble à un ordinateur indépendant (son propre système, son adresse IP, son disque), mais elle n'est qu'un programme qui tourne sur le serveur physique. Hyper-V est l'outil de Windows qui fait tourner ces VM.

## 3. Schéma simplifié

```
 Postes des bureaux             Bâtiments Label / COUPE
 (navigateur)                   (fibre -> TP-Link MC220L)
        \                              /
         \                            /
      Switchs Zyxel S21 / S22 (réseau local)
                     |
             Dell R450 (Windows + Hyper-V)
                     |
             switch virtuel Hyper-V
          /          |            \
   VM Domaine   VM GestionStock   autres VM...
   (DNS)        - serveur web (port 80)
                - PHP 8.4 / 8.5
                - MariaDB (local uniquement)
                     |
                     | sauvegarde chaque nuit à 2h
                     v
                 NAS QNAP (partage réseau)

 Routeur / pare-feu Zyxel USG FLEX : AUCUNE sortie Internet pour la VM GestionStock
```

## 4. Quel système dans la VM

### Retenu : Ubuntu Server LTS + Apache (pile « LAMP »)

C'est la suggestion de l'équipe technique. Une VM **Ubuntu Server 22.04.5 LTS** est déjà installée dans Hyper-V sur le PC de test.

- **Gratuit**, pas de licence Windows Server à acheter.
- **Léger** : pas d'interface graphique, la VM démarre vite et consomme peu.
- **Proche de l'environnement de développement** : l'image Docker du projet est basée sur Debian (la famille d'Ubuntu), avec les mêmes extensions PHP.
- Pile installée par `deploy/vm/installer.sh` : **Apache** (serveur web), **PHP-FPM 8.4** (exécute le code PHP, plusieurs requêtes en même temps), **MariaDB** (base de données, version fournie par Ubuntu).
- **L'application exige PHP 8.4 ou plus récent.** `installer.sh` choisit selon la version d'Ubuntu :

  | Ubuntu | Support standard jusqu'à | PHP installé |
  |---|---|---|
  | **26.04 LTS** (avril 2026) | 2031 | **8.5, des dépôts officiels d'Ubuntu** : aucun dépôt tiers |
  | 24.04 LTS | 2029 | 8.4, du dépôt tiers `ppa:ondrej/php` (Ubuntu fournit PHP 8.3, trop ancien) |
  | 22.04 LTS | avril 2027 | 8.4, du dépôt tiers `ppa:ondrej/php` (Ubuntu fournit PHP 8.1, trop ancien) |

  Les trois versions ont été testées (installation, connexion, sauvegarde, redémarrage, mise à jour), et la suite de tests de l'application passe sous PHP 8.5. L'installation peut se faire avec ou sans Internet (voir section 5).
- **Pour la VM du R450, Ubuntu 26.04 LTS est recommandé** : support le plus long, et les correctifs de sécurité de PHP arrivent directement par Ubuntu. Le dépôt `ppa:ondrej/php` ne publie pas de paquets pour 26.04, il est désormais étiqueté « deprecated » et en cours de remplacement par packages.sury.org : mieux vaut ne pas en dépendre en production.
- **Mettre à niveau Ubuntu sur place (22.04 → 26.04) n'est pas conseillé** : PHP changerait de version et de provenance en cours de route. Si la VM de test est restée en 22.04, installer une VM 26.04 neuve sur le R450 et y reprendre les données par une sauvegarde (`deploy/vm/LISEZMOI.md`, section 7 B).
- Au quotidien, il n'y a presque rien à faire. Les commandes utiles sont dans `deploy/vm/LISEZMOI.md`.

### Ressources de la VM (accordées par l'équipe)

| Ressource | Valeur |
|---|---|
| Processeur | 2 vCPU |
| Mémoire | 4 Go |
| Disque | 20 Go (le système occupe environ 5 Go, l'application moins de 200 Mo ; une sauvegarde compressée de la base pèse quelques Mo, donc 30 jours de sauvegardes tiennent largement) |
| Type de VM Hyper-V | Génération 2 |
| Démarrage automatique | « Toujours démarrer cette machine virtuelle automatiquement » au démarrage de l'hôte |

## 5. Réseau et accès

- **Toute modification du réseau, du DNS ou du NAS passe par le prestataire** qui gère le serveur : il a un plan d'adressage à respecter, et certaines manipulations ne seront pas forcément possibles.
- **VM de test** : elle est branchée sur le « Default Switch » d'Hyper-V, qui lui donne une adresse et un accès réseau via le PC (et Internet, utile pour l'installation). Ce réseau est privé au PC hôte : **le site n'est joignable que depuis ce PC**, et l'adresse de la VM peut changer quand le PC redémarre. Pour le faire tester par des collègues, il faudra brancher la VM sur un commutateur virtuel « Externe » (procédure : `deploy/vm/LISEZMOI.md`, section 6).
- **Adresse IP fixe** pour la VM de production (ou une réservation DHCP), choisie dans le plan d'adressage du prestataire, pour que l'adresse du site ne change jamais.
- **Nom DNS dans le Domaine**, par exemple `stock.<domaine>.local`. Les collègues tapent un nom plutôt qu'une IP, et si la VM change un jour d'adresse, seul le DNS est à modifier. Ce nom doit aussi être renseigné dans l'application (`APP_URL` dans `.env`) et dans Apache (`ServerName`) : `installer.sh` le demande.
- **Port 80 (HTTP) ouvert uniquement vers le réseau local.** Le pare-feu de la VM refuse tout le reste. MariaDB n'écoute que sur la VM elle-même (`127.0.0.1`) et n'est jamais joignable depuis le réseau.
- **Pas d'Internet** : une règle sur le Zyxel USG FLEX bloque toute sortie vers Internet depuis l'IP de la VM. Comment l'application s'installe et tourne malgré tout :
  - **Dépendances de l'application : aucun téléchargement sur la VM.** Les bibliothèques PHP (Composer, dossier `vendor/`) et les fichiers CSS/JS compilés (npm, dossier `public/build/`) sont récupérés sur le PC de développement, qui a Internet, par `deploy/vm/construire-archive.sh`, puis embarqués dans l'archive `GestionStock-vm-<date>.tar.gz`. La VM ne lance jamais `composer` ni `npm`. Une fois en service, l'application ne charge rien depuis Internet (polices et scripts inclus). Les mises à jour de l'application (`mettre-a-jour.sh`) passent aussi par une archive copiée sur le réseau local, sans Internet.
  - **Logiciels du système (Apache, PHP, MariaDB) : installés une seule fois par `apt`** dans `installer.sh`. C'est la seule étape qui peut avoir besoin d'Internet. Trois possibilités :
    1. installer sur la VM de test (qui a Internet par le « Default Switch »), puis l'exporter et l'importer sur le R450 : la VM de production n'a alors **jamais** besoin d'Internet (chemin prévu, `deploy/vm/LISEZMOI.md`, section 7 A) ;
    2. ouvrir Internet temporairement pour l'IP de la VM le temps de lancer `installer.sh` (une dizaine de minutes), puis refermer la règle ;
    3. installation entièrement hors-ligne (disponible depuis le 2026-11-25) : l'archive `GestionStock-vm-hors-ligne-ubuntu<version>-<date>.tar.gz`, construite par `deploy/vm/construire-archive.sh --hors-ligne 22.04 26.04`, embarque tous les paquets `.deb`. La VM n'a **jamais** besoin d'Internet. Procédure pour réinstaller la VM de test : `deploy/vm/LISEZMOI.md`, section 8.
  - Les mises à jour de sécurité d'Ubuntu passent elles aussi par `apt` : voir la section 9.
- **HTTPS (optionnel)** : en interne, HTTP suffit pour commencer. Si l'équipe le souhaite, on peut ajouter un certificat délivré par l'autorité de certification du Domaine, s'il y en a une.

## 6. Ce qui tourne en permanence dans la VM

Tous ces éléments démarrent tout seuls au démarrage de la VM, sans session ouverte, et redémarrent s'ils plantent :

| Élément | Rôle |
|---|---|
| Serveur web (Apache) | Reçoit les requêtes des navigateurs |
| PHP-FPM | Exécute l'application Laravel |
| MariaDB | Stocke les données (matériels, mouvements, utilisateurs…) |
| Planificateur | Lance `php artisan schedule:run` chaque minute (tâche cron `/etc/cron.d/gestion-stock`). C'est lui qui déclenche la sauvegarde de 2h définie dans `routes/console.php`. |

Si le serveur R450 redémarre (mise à jour Windows, coupure longue), Hyper-V relance la VM, qui relance elle-même tous ces éléments. Personne n'a besoin d'intervenir.

## 7. Sauvegardes

L'application sait déjà se sauvegarder (voir `config/sauvegarde.php`) :

- `php artisan sauvegarde:creer` : exporte la base chaque nuit à 2h, garde 30 jours de sauvegardes (`SAUVEGARDE_CONSERVATION_JOURS`) ;
- `php artisan sauvegarde:verifier` : restaure la dernière sauvegarde dans une base de test, pour s'assurer qu'elle est vraiment utilisable ;
- les administrateurs peuvent aussi lancer et télécharger une sauvegarde depuis la page *Sauvegardes* du site.

**Il reste à envoyer ces sauvegardes hors de la VM**, sinon une panne du disque emporterait les données et leurs sauvegardes en même temps :

1. créer sur le **NAS QNAP** un dossier partagé et un compte dédié à la VM ;
2. monter ce partage dans la VM (point de montage SMB, à valider avec le prestataire) ;
3. déclarer un disque `nas` dans `config/filesystems.php` qui pointe vers ce partage (à ajouter au code, il n'existe pas encore) ;
4. mettre `SAUVEGARDE_DISQUE_EXTERNE=nas` dans le `.env`. Chaque sauvegarde est alors copiée automatiquement sur le NAS.

En complément, la VM entière peut être incluse dans la politique de sauvegarde Hyper-V de l'équipe (export régulier ou outil de sauvegarde des VM). Elle se restaure alors d'un bloc.

## 8. Mettre à jour l'application

Une mise à jour ne doit jamais toucher à :

- `.env` : la configuration et les mots de passe ;
- `storage/` : les journaux et les sauvegardes locales ;
- la base de données, sauf par les migrations, qui ajoutent ou modifient des tables sans perdre les données.

Procédure prévue :

1. **Sur le PC de développement (avec Internet)** : construire une archive prête à l'emploi : code, dépendances PHP (`composer install --no-dev`) et assets compilés (`npm run build`), avec `deploy/vm/construire-archive.sh`.
2. **Copier l'archive sur la VM** par le réseau local (partage ou copie à distance).
3. **Lancer le script de mise à jour** (`deploy/vm/mettre-a-jour.sh`), qui :
   1. passe le site en maintenance (`php artisan down`) ;
   2. fait une sauvegarde de la base (`php artisan sauvegarde:creer`) ;
   3. remplace le code en gardant `.env` et `storage/` ;
   4. applique les migrations (`php artisan migrate --force`) ;
   5. reconstruit les caches (`php artisan config:cache`, `route:cache`, `view:cache`) ;
   6. remet le site en ligne (`php artisan up`).

Grâce à la sauvegarde de l'étape 2, on peut revenir en arrière si la mise à jour se passe mal.

## 9. Sécurité avant l'ouverture aux collègues

- `.env` en mode production : `APP_ENV=production`, `APP_DEBUG=false` (sinon les erreurs affichent des détails internes à l'écran).
- Mots de passe de la base générés aléatoirement, et pas ceux du développement (`laravel` / `root`).
- **Aucun compte de démo sur la VM** : `installer.sh` ne crée que les comptes administrateurs demandés. Pendant les tests, deux administrateurs : le développeur et l'opérateur technique principal. Les autres utilisateurs (accueil, comptabilité, technique…) sont créés depuis le site, avec le rôle adapté. Un administrateur de plus se crée avec :
  `sudo -u www-data php artisan app:create-admin <email> --prenom=... --nom=...`
- Mises à jour de sécurité du système de la VM : à faire de temps en temps, en ouvrant brièvement Internet ou via un miroir interne si l'équipe en a un.

## 10. Questions pour l'équipe technique

1. Le Dell R450 a-t-il la place pour une VM de plus (2 vCPU, 2 à 4 Go de RAM, 30 Go de disque) ?
> 2 threads, 4 Go RAM, 20Go Disque.

2. Quel système acceptez-vous de maintenir dans la VM : Linux (Debian/Ubuntu) ou Windows Server ? Si Windows Server, une licence est-elle disponible ?
> Utilisation de HyperV sur PC Windows intel core i3 16Go RAM en guise d'intermédiare, VM avec operating system au choix, ubuntu 22.04.5 LTS server a été suggéré (et déjà installé sur HyperV en local) pour faire des premiers tests, mais tout OS possible. Une fois que le site/l'app est opérationnel, l'intégrer au serveur hôte (voir 4. pour détails.)

3. Sur quel switch virtuel / VLAN brancher la VM ?
> Tant que la VM est en local, la gestion du switch sera faite de façon autonome. Hyperviseur créera un switch défaut qui pourra se connecter aux ressources de l'ordinateur, dont l'adaptateur réseau (et potentiellement un accès internet). personnalisation switch possible (vlan)

4. Pouvez-vous lui attribuer une IP fixe et un nom dans le DNS du Domaine ?
> Oui pour l'IP. Windows va te donner une adresse IP mais il y a un plan à respecter dû au prestataire de l'entreprise qui s'occupe du serveur. toute manipulation n'est pas forcément possible. Applicable aux questions suivantes.

5. Peut-on avoir un dossier partagé sur le NAS QNAP, avec un compte dédié, pour les sauvegardes ?
> Possible, mais il faudra passer par une manipulation de VM à faire valider par le prestataire.

6. Pouvez-vous bloquer la sortie Internet de la VM sur le Zyxel USG FLEX, et l'ouvrir temporairement pour l'installation ?
> Via l'adresse IP et son port, ou la possibilité d'utiliser le nom du poste/serveur si celui-ci a bien été déclaré dans les paramètres du site web. Bien faire la correspondance entre l'ip et le nom du poste (normalement fait automatiquement si on passe par lamp/apache/php/mysql. Pareil, de simples suggestions. Autres choix possibles).

### Réponses complémentaires (2026-11-19)

- **Blocage d'Internet (question 6)** : la réponse porte sur l'accès au site (IP/port ou nom du serveur), pas sur la règle du pare-feu. Il restait à savoir si la sortie Internet de la VM de production peut être bloquée sur le Zyxel USG FLEX, et ouverte temporairement pour l'installation et les mises à jour de sécurité (à voir avec le prestataire).
> Actuellement, la VM locale est connectée à internet via DHCP, d'où on a pu récupérer des mises à jour, supposément pour la nouvelle version Ubuntu 26.04 LTS sortie en avril 2026. Il est probable qu'on puisse simplement redéployer les changements de la VM locale pour l'installation et les mises à jour.

- Les VM sont-elles déjà sauvegardées (export, outil dédié) ? Peut-on y ajouter celle-ci ?
> Probablement oui.

- Quand le serveur redémarre-t-il (mises à jour Windows, maintenance) ?
> Le serveur est sucseptible de redémarrer pour diverses raisons, comme la maintenance, mais on m'a assuré que cela ne causerait pas de problème car HyperV est capable de relancer le serveur et rétablir le site sur le réseau local.

- Qui aura accès à la VM pour l'administrer, et comment (console Hyper-V, Bureau à distance, SSH) ?
> Ce point là n'est pas encore décidé. À priori l'objectif est de distribuer l'outil pour tous les membres du staff, accueil, comptabilité, technique et autres, mais pour le moment, en phase de tests, il y aura moi et l'opérateur technique principal. Je propose de créer deux comptes administrateurs pour progresser.

### Encore à confirmer

- La version exacte d'Ubuntu de la VM de test, après ses mises à jour : `lsb_release -a`. Une simple mise à jour (`apt upgrade`) ne fait pas passer de 22.04 à 26.04 ; seul `do-release-upgrade` le fait.
- Le blocage de la sortie Internet de la VM de production sur le Zyxel USG FLEX (avec le prestataire).
- Les accès d'administration de la VM (console Hyper-V, SSH…), à décider.

### Premier essai sur la VM de test (2026-11-19)

- L'archive a été copiée sur la VM par `scp` depuis le PC hôte (SSH activé sur la VM), puis `installer.sh` a été lancé : l'installation a réussi.
- Le site s'ouvre avec l'adresse de la VM depuis le navigateur du PC hôte, mais pas depuis un autre ordinateur. C'est le comportement normal du « Default Switch » (voir section 5). Le passage sur un commutateur externe est reporté à la phase de tests par les collègues.

## 11. Prochaines étapes

1. **VM de test** (PC Hyper-V de l'équipe) : construire l'archive (`deploy/vm/construire-archive.sh`), la copier sur la VM, lancer `installer.sh` avec les deux comptes administrateurs. *Fait le 2026-11-19 : le site fonctionne depuis le PC hôte.*
   - Plus tard : brancher la VM sur un commutateur virtuel « Externe » (`deploy/vm/LISEZMOI.md`, section 6), puis faire tester le site par quelques collègues.
2. Vérifier sur la VM de test : redémarrage automatique, sauvegarde de 2h, `sauvegarde:verifier`, une mise à jour avec `mettre-a-jour.sh`.
3. Avec le prestataire : IP fixe et nom DNS de la VM de production, dossier partagé sur le NAS, blocage d'Internet, accès d'administration.
4. Ajouter le disque `nas` (section 7) une fois le partage obtenu.
5. **VM de production** sur le R450 (Ubuntu 26.04 de préférence) : export / import de la VM de test, ou installation neuve avec reprise des données (`deploy/vm/LISEZMOI.md`, section 7). Puis IP fixe, nom du site, comptes des collègues et ouverture à tous.
