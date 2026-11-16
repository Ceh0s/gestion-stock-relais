# Passage en production : une machine virtuelle dédiée sur le serveur de la baie

Notes du 2026-11-16. Elles remplacent celles du 2026-11-13, qui prévoyaient de faire tourner le pack portable Windows sur un PC ou directement sur le serveur.

## 1. En résumé

- **Gestion Stock est un site web interne**, pas un logiciel à installer sur chaque poste. Un seul serveur le fait tourner, et les collègues l'ouvrent dans leur navigateur (Edge, Firefox, Chrome) avec une adresse du type `http://stock.<domaine>.local`.
- **Ce site ne doit jamais être accessible depuis Internet**, ni aller chercher quoi que ce soit sur Internet. Il fonctionne déjà entièrement hors-ligne : les polices et les scripts sont embarqués dans l'application.
- **Cible de production : une machine virtuelle (VM) dédiée**, créée dans Hyper-V sur le serveur Dell R450 de la baie, à côté des VM existantes (Domaine, Messagerie, Compta, Seafile…).
- **Le pack portable Windows (`deploy/windows/`) reste l'outil de démonstration** sur un PC de test. Il n'est pas prévu pour la production.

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
                - PHP 8.4
                - MariaDB (local uniquement)
                     |
                     | sauvegarde chaque nuit à 2h
                     v
                 NAS QNAP (partage réseau)

 Routeur / pare-feu Zyxel USG FLEX : AUCUNE sortie Internet pour la VM GestionStock
```

## 4. Quel système dans la VM

### Recommandé : Linux (Debian 12 ou Ubuntu Server 24.04 LTS)

- **Gratuit**, pas de licence Windows Server à acheter.
- **Léger** : pas d'interface graphique, la VM démarre vite et consomme peu.
- **C'est l'environnement de développement.** L'image Docker du projet (`docker/php/Dockerfile`) est basée sur Debian, avec les mêmes extensions PHP. Ce qui marche en développement marchera en production.
- Pile installée : **Nginx** (serveur web), **PHP-FPM 8.4** (exécute le code PHP, plusieurs requêtes en même temps), **MariaDB 11** (base de données).
- Inconvénient : quelqu'un sur place doit accepter d'administrer une VM Linux. Au quotidien, il n'y a presque rien à faire. Les commandes utiles seront documentées.

### Alternative : Windows Server

- Plus familier pour l'équipe informatique (le reste de l'infrastructure est sous Windows).
- On réutiliserait le contenu du pack portable, mais en **services Windows** (démarrage automatique, sans fenêtre ouverte), avec **Caddy** comme serveur web à la place de `php artisan serve`, qui ne traite qu'une requête à la fois.
- Inconvénients : une licence Windows Server en plus, une VM plus lourde, et des scripts à écrire spécialement (services, tâches planifiées).

### Ressources à prévoir pour la VM

| Ressource | Valeur indicative |
|---|---|
| Processeur | 2 vCPU |
| Mémoire | 2 Go (Linux) / 4 Go (Windows Server) |
| Disque | 30 Go (le système, l'application, la base et 30 jours de sauvegardes locales) |
| Type de VM Hyper-V | Génération 2 |
| Démarrage automatique | « Toujours démarrer cette machine virtuelle automatiquement » au démarrage de l'hôte |

## 5. Réseau et accès

- **Adresse IP fixe** pour la VM (ou une réservation DHCP), pour que l'adresse du site ne change jamais.
- **Nom DNS dans le Domaine**, par exemple `stock.<domaine>.local`. Les collègues tapent un nom plutôt qu'une IP, et si la VM change un jour d'adresse, seul le DNS est à modifier.
- **Port 80 (HTTP) ouvert uniquement vers le réseau local.** Le pare-feu de la VM refuse tout le reste. MariaDB n'écoute que sur la VM elle-même (`127.0.0.1`) et n'est jamais joignable depuis le réseau.
- **Pas d'Internet** : une règle sur le Zyxel USG FLEX bloque toute sortie vers Internet depuis l'IP de la VM. Pour l'installation, deux options :
  1. ouvrir Internet temporairement le temps d'installer les paquets, puis fermer la règle (le plus simple) ;
  2. installation entièrement hors-ligne, avec tout le nécessaire préparé à l'avance sur une clé USB ou un partage (plus long à préparer).
- **HTTPS (optionnel)** : en interne, HTTP suffit pour commencer. Si l'équipe le souhaite, on peut ajouter un certificat délivré par l'autorité de certification du Domaine, s'il y en a une.

## 6. Ce qui tourne en permanence dans la VM

Tous ces éléments démarrent tout seuls au démarrage de la VM, sans session ouverte, et redémarrent s'ils plantent :

| Élément | Rôle |
|---|---|
| Serveur web (Nginx ou Caddy) | Reçoit les requêtes des navigateurs |
| PHP-FPM | Exécute l'application Laravel |
| MariaDB | Stocke les données (matériels, mouvements, utilisateurs…) |
| Planificateur | Lance `php artisan schedule:run` chaque minute (cron sous Linux, tâche planifiée sous Windows). C'est lui qui déclenche la sauvegarde de 2h définie dans `routes/console.php`. |

Si le serveur R450 redémarre (mise à jour Windows, coupure longue), Hyper-V relance la VM, qui relance elle-même tous ces éléments. Personne n'a besoin d'intervenir.

## 7. Sauvegardes

L'application sait déjà se sauvegarder (voir `config/sauvegarde.php`) :

- `php artisan sauvegarde:creer` : exporte la base chaque nuit à 2h, garde 30 jours de sauvegardes (`SAUVEGARDE_CONSERVATION_JOURS`) ;
- `php artisan sauvegarde:verifier` : restaure la dernière sauvegarde dans une base de test, pour s'assurer qu'elle est vraiment utilisable ;
- les administrateurs peuvent aussi lancer et télécharger une sauvegarde depuis la page *Sauvegardes* du site.

**Il reste à envoyer ces sauvegardes hors de la VM**, sinon une panne du disque emporterait les données et leurs sauvegardes en même temps :

1. créer sur le **NAS QNAP** un dossier partagé et un compte dédié à la VM ;
2. monter ce partage dans la VM (point de montage SMB sous Linux, lecteur réseau sous Windows) ;
3. déclarer un disque `nas` dans `config/filesystems.php` qui pointe vers ce partage (à ajouter au code, il n'existe pas encore) ;
4. mettre `SAUVEGARDE_DISQUE_EXTERNE=nas` dans le `.env`. Chaque sauvegarde est alors copiée automatiquement sur le NAS.

En complément, la VM entière peut être incluse dans la politique de sauvegarde Hyper-V de l'équipe (export régulier ou outil de sauvegarde des VM). Elle se restaure alors d'un bloc.

## 8. Mettre à jour l'application

Une mise à jour ne doit jamais toucher à :

- `.env` : la configuration et les mots de passe ;
- `storage/` : les journaux et les sauvegardes locales ;
- la base de données, sauf par les migrations, qui ajoutent ou modifient des tables sans perdre les données.

Procédure prévue :

1. **Sur le PC de développement (avec Internet)** : construire une archive prête à l'emploi : code, dépendances PHP (`composer install --no-dev`) et assets compilés (`npm run build`), comme le fait déjà `deploy/windows/construire-pack.sh` pour le pack.
2. **Copier l'archive sur la VM** par le réseau local (partage ou copie à distance).
3. **Lancer le script de mise à jour** (`mettre-a-jour.sh`, à écrire), qui :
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
- **Supprimer ou changer les comptes de démo** (`admin@gestion-stock.local`, etc., mot de passe `password`). Créer le vrai compte administrateur avec :
  `php artisan app:create-admin <email> --prenom=... --nom=...`
- Mises à jour de sécurité du système de la VM : à faire de temps en temps, en ouvrant brièvement Internet ou via un miroir interne si l'équipe en a un.

## 10. Questions pour l'équipe technique

1. Le Dell R450 a-t-il la place pour une VM de plus (2 vCPU, 2 à 4 Go de RAM, 30 Go de disque) ?
2. Quel système acceptez-vous de maintenir dans la VM : Linux (Debian/Ubuntu) ou Windows Server ? Si Windows Server, une licence est-elle disponible ?
3. Sur quel switch virtuel / VLAN brancher la VM ?
4. Pouvez-vous lui attribuer une IP fixe et un nom dans le DNS du Domaine ?
5. Peut-on avoir un dossier partagé sur le NAS QNAP, avec un compte dédié, pour les sauvegardes ?
6. Pouvez-vous bloquer la sortie Internet de la VM sur le Zyxel USG FLEX, et l'ouvrir temporairement pour l'installation ?
7. Les VM sont-elles déjà sauvegardées (export, outil dédié) ? Peut-on y ajouter celle-ci ?
8. Quand le serveur redémarre-t-il (mises à jour Windows, maintenance) ?
9. Qui aura accès à la VM pour l'administrer, et comment (console Hyper-V, Bureau à distance, SSH) ?

## 11. Prochaines étapes

1. Obtenir les réponses de l'équipe technique, surtout le choix du système.
2. Écrire le script d'installation pour le système retenu (dans `deploy/vm/`) : paquets, serveur web, base, `.env` de production, planificateur.
3. Écrire le script de mise à jour (section 8) et ajouter le disque `nas` (section 7).
4. Tester l'ensemble dans une VM locale (Hyper-V ou VirtualBox) avant de toucher au vrai serveur.
5. Installation sur le R450, création des vrais comptes, puis ouverture aux collègues.
