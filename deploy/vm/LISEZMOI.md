# Gestion Stock Relais : installation sur une VM Ubuntu Server

Ce dossier installe et met à jour l'application sur une VM **Ubuntu Server 22.04, 24.04 ou 26.04** (Hyper-V), avec Apache, PHP-FPM et MariaDB. Ubuntu 26.04 est recommandé pour le serveur de production (support jusqu'en 2031). Les collègues ouvrent ensuite le site dans leur navigateur, depuis le réseau local. Le contexte et les choix sont décrits dans `PASSAGE-EN-PRODUCTION.md` (dossier `deploy/` du projet).

## Deux sortes d'archives

| Archive | Contenu | Usage |
|---|---|---|
| `GestionStock-vm-hors-ligne-ubuntu22.04-AAAA-MM-JJ.tar.gz` (idem `26.04`) | Application + **tous les paquets système** (Apache, PHP, MariaDB et leurs dépendances) | Installation **sans aucun accès à Internet**. Prendre celle de la version d'Ubuntu de la VM (`lsb_release -a`) |
| `GestionStock-vm-AAAA-MM-JJ.tar.gz` | Application seule, beaucoup plus légère | Mises à jour (`mettre-a-jour.sh`), ou installation d'une VM qui a Internet |

`installer.sh` reconnaît l'archive tout seul : si le dossier `paquets/` est présent, il n'utilise que lui. Les archives sont construites sur le PC de développement par `deploy/vm/construire-archive.sh` (avec `--hors-ligne 22.04 26.04` pour la première sorte).

Les paquets embarqués sont une photo prise à la date de l'archive. Les correctifs de sécurité publiés ensuite demandent Internet (`apt upgrade`). Une installation hors-ligne d'Ubuntu 22.04 n'ajoute pas le dépôt `ppa:ondrej/php` à la VM : PHP ne reçoit alors aucun correctif par `apt upgrade`, sauf si ce dépôt y était déjà.

## Contenu de l'archive

| Fichier | Rôle |
|---|---|
| `app/` | L'application, prête à l'emploi |
| `installer.sh` | Première installation (une seule fois par VM) |
| `mettre-a-jour.sh` | Installation d'une nouvelle version, sans perte de données |
| `desinstaller.sh` | Retrait complet, avec mise de côté des données (section 8) |
| `paquets/` | Paquets système `.deb` (archive hors-ligne seulement) |
| `paquets.sh` | Liste des paquets système, utilisée par `installer.sh` |
| `env.production`, `gestion-stock.conf`, `php-gestion-stock.ini` | Modèles de configuration utilisés par les scripts |
| `app/VERSION` | Version du code (copiée avec l'application : `cat /var/www/gestion-stock/VERSION` sur la VM) |

`app/` contient déjà toutes les dépendances de l'application : bibliothèques PHP (`vendor/`) et CSS/JS compilés (`public/build/`). Rien n'est téléchargé pour l'application sur la VM, ni à l'installation, ni pendant son fonctionnement, ni lors des mises à jour.

### Version de PHP

| Ubuntu | PHP | Provenance |
|---|---|---|
| 26.04 | 8.5 | Dépôts officiels d'Ubuntu |
| 22.04, 24.04 | 8.4 | Dépôt `ppa:ondrej/php` (les versions d'Ubuntu sont trop anciennes) |

Dans les commandes ci-dessous, **remplacer `8.X` par la version de PHP de la VM** (`php -v` l'affiche), par exemple `php8.5-fpm`.

## 1. Copier l'archive sur la VM

Depuis un poste du réseau qui a l'archive et son fichier d'empreinte `.sha256` :

```bash
scp GestionStock-vm-AAAA-MM-JJ.tar.gz GestionStock-vm-AAAA-MM-JJ.tar.gz.sha256 <utilisateur>@<ip-de-la-vm>:~
```

(Remplacer par le nom complet de l'archive choisie, par exemple `GestionStock-vm-hors-ligne-ubuntu22.04-AAAA-MM-JJ.tar.gz`.)

Sous Windows, `scp` est disponible dans PowerShell. Si l'archive arrive sur une clé USB, brancher la clé sur le PC hôte (pas sur la VM) et envoyer les fichiers depuis la clé, par exemple si elle est en `E:` :

```powershell
scp E:\GestionStock-vm-AAAA-MM-JJ.tar.gz E:\GestionStock-vm-AAAA-MM-JJ.tar.gz.sha256 <utilisateur>@<ip-de-la-vm>:~
```

Puis, sur la VM :

```bash
sha256sum -c GestionStock-vm-AAAA-MM-JJ.tar.gz.sha256   # doit répondre « OK » (ou « Réussi »)
rm -rf GestionStock-vm                                  # retire l'ancienne archive extraite, s'il y en a une
tar -xzf GestionStock-vm-AAAA-MM-JJ.tar.gz
cd GestionStock-vm
```

## 2. Première installation

**Archive hors-ligne : Internet n'est jamais nécessaire.** Avec l'archive légère, la VM doit avoir accès à Internet le temps de l'installation : seul `apt` s'en sert, pour installer Apache, PHP et MariaDB (et PHP 8.4 du dépôt `ppa:ondrej/php` sur 22.04/24.04).

```bash
sudo ./installer.sh
```

Le script demande :

- le **nom du site** : l'adresse IP de la VM (proposée par défaut) ou, une fois le DNS créé, un nom comme `stock.mondomaine.local` ;
- l'**email, le prénom et le nom** de chaque compte administrateur. Après le premier, le script propose d'en ajouter un autre (par exemple un pour le développeur et un pour l'opérateur technique).

Il installe ensuite tout le nécessaire en quelques minutes, puis **affiche le mot de passe de chaque administrateur une seule fois** : notez-les, puis changez-les depuis la page *Profil* du site.

Aucun compte de démonstration n'est créé. Les autres comptes se créent depuis le site (menu *Utilisateurs*).

Ce que l'installation met en place :

- le site sur le port 80 (Apache), servi par PHP-FPM ;
- la base MariaDB `gestion_stock`, accessible uniquement depuis la VM, avec un mot de passe aléatoire (dans `/var/www/gestion-stock/.env`) ;
- la base `gestion_stock_test`, utilisée pour vérifier les sauvegardes ;
- la sauvegarde automatique chaque nuit à 2h (`/etc/cron.d/gestion-stock`) ;
- une première sauvegarde, faite et restaurée dans `gestion_stock_test` dès la fin de l'installation : si les sauvegardes ne marchent pas sur cette VM, l'installation s'arrête en le disant ;
- le pare-feu : seuls les ports 80 (site) et 22 (SSH) sont ouverts ;
- le redémarrage automatique de tous les services avec la VM.

Journal détaillé : `/var/log/gestion-stock-installation.log`.

## 3. Mettre à jour l'application

Avec la nouvelle archive (construite sur le PC de développement par `deploy/vm/construire-archive.sh`), copiée et extraite sur la VM comme à l'étape 1 :

```bash
cd GestionStock-vm
sudo ./mettre-a-jour.sh
```

Le site passe en maintenance une à deux minutes. Le script sauvegarde la base, garde une copie du code actuel dans `/var/www/gestion-stock.precedent`, installe le nouveau code, applique les migrations, puis remet le site en ligne. `.env` et `storage/` (journaux, sauvegardes) ne sont jamais modifiés. Dans la configuration d'Apache, seule la taille maximale des envois (`LimitRequestBody`) est mise à jour. Internet n'est pas nécessaire.

### Revenir à la version précédente

Si la mise à jour échoue, le site reste en maintenance. Pour revenir en arrière :

```bash
# 1. Restaurer le code précédent
sudo rsync -a --delete --exclude=/.env --exclude=/storage/ /var/www/gestion-stock.precedent/ /var/www/gestion-stock/

# 2. Si des migrations ont déjà été appliquées : restaurer la sauvegarde faite juste avant la mise à jour
ls -t /var/www/gestion-stock/storage/app/private/sauvegardes/ | head -1
sudo sh -c 'gunzip < /var/www/gestion-stock/storage/app/private/sauvegardes/<fichier>.sql.gz | mariadb gestion_stock'

# 3. Reconstruire les caches et remettre en ligne
cd /var/www/gestion-stock
sudo -u www-data php artisan optimize
sudo systemctl reload php8.X-fpm
sudo -u www-data php artisan up
```

Pour revenir à d'anciennes données (erreur de saisie, import raté…) : page **Sauvegardes**, bouton **Restaurer** sur la ligne voulue. L'état actuel est sauvegardé juste avant (ligne « Avant restauration de … »), donc on peut toujours annuler en restaurant cette ligne. Une sauvegarde téléchargée plus tôt (fichier `.sql.gz`) s'ajoute à la liste avec **Importer une sauvegarde**, puis se restaure de la même façon. Le mode d'emploi pas à pas est dans l'application : lien **Guide : trouver et importer une sauvegarde** de cette page.

Les photos des matériels sont dans la base, donc dans chaque sauvegarde : compter 200 à 500 Ko par photo et par sauvegarde conservée. Surveiller l'espace avec `df -h /` ; si le disque se remplit, baisser `SAUVEGARDE_CONSERVATION_JOURS` dans `.env`, puis `sudo -u www-data php artisan optimize`.

## 4. Commandes utiles

Toutes les commandes `artisan` se lancent depuis `/var/www/gestion-stock`, avec l'utilisateur `www-data` :

```bash
cd /var/www/gestion-stock

sudo -u www-data php artisan sauvegarde:creer      # sauvegarde immédiate
sudo -u www-data php artisan sauvegarde:verifier   # restaure la dernière sauvegarde dans gestion_stock_test et compare
sudo -u www-data php artisan app:create-admin <email> --prenom=... --nom=...   # nouveau compte administrateur
sudo -u www-data php artisan down / up             # maintenance / remise en ligne
cat VERSION                                        # version du code installé
```

| Besoin | Commande |
|---|---|
| État des services | `systemctl status apache2 php8.X-fpm mariadb` |
| Redémarrer le site | `sudo systemctl restart php8.X-fpm apache2` |
| Erreurs de l'application | `ls /var/www/gestion-stock/storage/logs/` (un fichier par jour) |
| Erreurs d'Apache | `/var/log/apache2/gestion-stock-erreurs.log` |
| Sauvegardes | `/var/www/gestion-stock/storage/app/private/sauvegardes/` (30 jours conservés) |
| Pare-feu | `sudo ufw status` |
| Mises à jour de sécurité d'Ubuntu (avec Internet) | `sudo apt update && sudo apt upgrade` |

## 5. Changer le nom ou l'adresse du site

Par exemple, quand le nom DNS `stock.mondomaine.local` est créé :

1. dans `/var/www/gestion-stock/.env`, modifier `APP_URL=http://stock.mondomaine.local` ;
2. dans `/etc/apache2/sites-available/gestion-stock.conf`, modifier `ServerName stock.mondomaine.local` ;
3. appliquer :

```bash
cd /var/www/gestion-stock && sudo -u www-data php artisan optimize
sudo systemctl reload apache2
```

## 6. Rendre le site accessible depuis les autres postes (VM de test)

### Pourquoi seul le PC hôte voit le site

Par défaut, la VM de test est branchée sur le **« Default Switch »** de Hyper-V. C'est un petit réseau privé (NAT), interne au PC qui héberge la VM :

```
  Autre poste du LAN ──✗──┐
                          │  réseau de l'entreprise
  PC Windows hôte ────────┘
     │
     └── Default Switch (réseau privé 172.x, joignable depuis l'hôte seulement)
            └── VM Ubuntu
```

- La VM reçoit une adresse en `172.x.x.x` que seul le PC hôte peut joindre. Elle peut sortir vers Internet à travers l'hôte, mais aucun autre poste ne peut entrer vers elle.
- **Le site marche donc depuis le navigateur du PC hôte, et uniquement depuis lui.** Le pare-feu de la VM (`ufw` autorise le port 80 pour tout le monde) et SSH/scp n'y sont pour rien.
- L'adresse du Default Switch **peut changer à chaque redémarrage du PC hôte**, et l'IP de la VM avec elle.

Pour tester seul, cela suffit. Pour faire tester le site par des collègues, il faut brancher la VM sur le réseau de l'entreprise.

### Brancher la VM sur le réseau de l'entreprise (commutateur « Externe »)

À faire avec l'équipe technique. Ajouter une machine sur le LAN peut demander l'accord du prestataire (plan d'adressage).

1. Sur le PC hôte : **Hyper-V Manager → Gestionnaire de commutateurs virtuels → Nouveau commutateur réseau virtuel → Externe**. Choisir la carte réseau **filaire** du PC (le Wi-Fi fonctionne mal avec un commutateur externe) et laisser cochée « Autoriser le système d'exploitation de gestion à partager cette carte réseau ». Le réseau du PC hôte se coupe quelques secondes pendant la création.
2. **Paramètres de la VM → Carte réseau** : choisir ce nouveau commutateur.
3. Dans la VM, `ip -br addr` affiche la nouvelle adresse, cette fois dans la plage du réseau de l'entreprise (attribuée par le DHCP du LAN).
4. Mettre à jour le nom ou l'adresse du site avec cette adresse (section 5).
5. Tester `http://<nouvelle-adresse>` depuis un autre poste branché sur le même réseau (pas depuis un Wi-Fi invité séparé).

Sur le R450, la VM sera de toute façon sur un commutateur externe, avec une adresse fixe (section 7, « Adresse IP fixe »).

## 7. Passer de la VM de test au serveur R450

Deux façons de faire, à choisir avec l'équipe technique.

### A. Déplacer la VM de test telle quelle (export / import Hyper-V)

Le plus rapide si la VM de test tourne déjà sous la version d'Ubuntu voulue pour la production (`lsb_release -a`).

1. Sur le PC de test, dans le Gestionnaire Hyper-V : arrêter la VM, puis *Exporter*.
2. Copier le dossier exporté sur le R450, puis *Importer une machine virtuelle* (choisir « Copier la machine virtuelle »). Cocher ensuite « Toujours démarrer cette machine virtuelle automatiquement » dans ses paramètres.
3. Brancher la VM sur le switch virtuel indiqué par le prestataire, puis lui donner son adresse IP fixe (voir plus bas).
4. Mettre à jour le nom ou l'adresse du site (section 5).
5. Choisir ce qu'on fait des données saisies pendant les tests :
   - **les garder** : rien à faire ;
   - **repartir d'une base vide** (efface TOUT, y compris les comptes) :

     ```bash
     cd /var/www/gestion-stock
     sudo -u www-data php artisan migrate:fresh --force
     sudo -u www-data php artisan app:create-admin <email> --prenom=... --nom=...   # pour chaque administrateur
     ```

### B. Installer une VM neuve sur le R450

Recommandé si la VM de test est en Ubuntu 22.04 et que la production doit être en 26.04. Mettre à niveau Ubuntu sur place (`do-release-upgrade`) n'est pas conseillé : PHP changerait de version et de provenance en cours de route.

1. Créer une VM Ubuntu Server 26.04 (génération 2) sur le R450, lui donner son IP fixe, puis suivre les sections 1 et 2.
2. Pour reprendre les données de test : copier la dernière sauvegarde de la VM de test (`storage/app/private/sauvegardes/*.sql.gz`) sur la nouvelle VM, puis :

   ```bash
   sudo sh -c 'gunzip < gestion_stock_<date>.sql.gz | mariadb gestion_stock'
   cd /var/www/gestion-stock && sudo -u www-data php artisan optimize
   ```

   Les comptes de la VM de test (y compris les administrateurs) reviennent avec la sauvegarde.

### Adresse IP fixe (netplan)

À faire avec l'adresse, la passerelle et le DNS fournis par le prestataire. `ip -br addr` donne le nom de la carte réseau (souvent `eth0` sous Hyper-V).

1. Empêcher cloud-init de réécrire la configuration réseau :

   ```bash
   echo 'network: {config: disabled}' | sudo tee /etc/cloud/cloud.cfg.d/99-disable-network-config.cfg
   ```

2. Remplacer le contenu du fichier de `/etc/netplan/` (souvent `50-cloud-init.yaml`) par, en adaptant les valeurs :

   ```yaml
   network:
     version: 2
     ethernets:
       eth0:
         dhcp4: false
         addresses: [192.168.1.50/24]
         routes:
           - to: default
             via: 192.168.1.1
         nameservers:
           addresses: [192.168.1.10]
   ```

3. Appliquer : `sudo netplan try` (revient en arrière tout seul si la connexion est perdue), puis `sudo netplan apply`.

## 8. Réinstaller sur la même VM, en gardant les données

À utiliser pour repartir d'une installation propre, par exemple pour essayer l'installation hors-ligne. Pour une simple nouvelle version de l'application, utiliser `mettre-a-jour.sh` (section 3).

1. **Choisir l'archive** : `lsb_release -a` doit correspondre à la version d'Ubuntu de l'archive, et `uname -m` doit afficher `x86_64`.
2. **Se protéger avant de commencer** : dans le Gestionnaire Hyper-V, clic droit sur la VM → *Point de contrôle*. Télécharger aussi une sauvegarde depuis la page *Sauvegardes* du site.
3. **Copier et extraire l'archive hors-ligne** (section 1). Il faut environ 2 Go libres sur la VM (`df -h /`).
4. **Couper Internet pour la durée de l'essai** (facultatif, pour prouver que l'installation s'en passe). Depuis la console Hyper-V, ou par SSH depuis le PC hôte :

   ```bash
   ip route                          # noter la ligne « default via ... »
   sudo ip route del default         # revient tout seul au redémarrage de la VM
   ping -c 2 1.1.1.1                 # doit échouer
   ```

   Par SSH depuis un autre réseau, la connexion serait coupée : dans ce cas, passer par la console Hyper-V.
5. **Désinstaller** :

   ```bash
   cd ~/GestionStock-vm
   sudo ./desinstaller.sh
   ```

   Le script sauvegarde la base, vérifie que la sauvegarde se restaure, met les données de côté dans `/var/backups/gestion-stock/<date>/`, puis retire le site, Apache, PHP et MariaDB. Si la sauvegarde échoue, il s'arrête et remet le site en ligne.
6. **Réinstaller en reprenant les données**, avec la commande affichée à la fin de l'étape 5 :

   ```bash
   sudo ./installer.sh --restaurer /var/backups/gestion-stock/<date>
   ```

   Seul le nom du site est demandé. Les comptes et les mots de passe sont ceux d'avant. Chacun doit se reconnecter. Le `.env` est neuf : un réglage ajouté à la main (par exemple `SAUVEGARDE_DISQUE_EXTERNE`) est à reporter depuis `/var/backups/gestion-stock/<date>/site/.env`.
7. **Vérifier** : ouvrir le site, se connecter avec un ancien compte, comparer le nombre de matériels, puis redémarrer la VM (`sudo reboot`) et rouvrir le site. Le redémarrage rétablit aussi Internet.

**En cas de problème** : *Appliquer* le point de contrôle dans Hyper-V ramène la VM à l'état de l'étape 2. Les données restent aussi dans `/var/backups/gestion-stock/<date>/` : `base.sql.gz` (la base), `sauvegardes/`, `site/` (code et `.env`) et `mysql/` (fichiers bruts de MariaDB).

**Quand tout fonctionne**, après quelques jours : supprimer le point de contrôle dans Hyper-V (il grossit avec le temps) et, si on le souhaite, `sudo rm -r /var/backups/gestion-stock/<date>`. Ce dossier contient des données et des mots de passe : il n'est lisible que par root.
