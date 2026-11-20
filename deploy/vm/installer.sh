#!/usr/bin/env bash
# Installation unique de Gestion Stock Relais sur une VM Ubuntu Server (22.04, 24.04 ou 26.04).
# Installe Apache + PHP-FPM + MariaDB, la base, l'application, le planificateur et le pare-feu.
#
# Usage, dans le dossier de l'archive extraite, sur la VM :
#   sudo ./installer.sh
#
# Necessite Internet le temps de l'installation (paquets Ubuntu, et sur 22.04/24.04 PHP 8.4 du depot ppa:ondrej/php).
# Seul apt utilise Internet : l'application et ses dependances (vendor/, public/build/) sont deja dans l'archive.
# Ne cree AUCUN compte de demonstration : seulement les comptes administrateurs demandes.

set -euo pipefail

SOURCE=$(cd "$(dirname "$0")" && pwd)
DEST=/var/www/gestion-stock
JOURNAL=/var/log/gestion-stock-installation.log

etape() { printf '\n==> %s\n' "$*"; }
erreur() { printf '\nERREUR : %s\n' "$*" >&2; exit 1; }
artisan() { (cd "$DEST" && sudo -u www-data php artisan "$@"); }

trap 'printf "\nERREUR pendant l installation (ligne %s). Detail dans %s\n" "$LINENO" "$JOURNAL" >&2' ERR

# --- Verifications -----------------------------------------------------------

[[ $EUID -eq 0 ]] || erreur "lancer ce script en root : sudo ./installer.sh"
[[ -d $SOURCE/app && -f $SOURCE/app/artisan ]] || erreur "dossier app/ introuvable a cote du script (archive incomplete ?)."
[[ ! -f $DEST/.env ]] || erreur "l'application est deja installee dans $DEST. Pour une nouvelle version : ./mettre-a-jour.sh"

# shellcheck source=/dev/null
. /etc/os-release
if [[ ${ID:-} != ubuntu || ! ${VERSION_ID:-} =~ ^(22\.04|24\.04|26\.04)$ ]]; then
    echo "Attention : systeme teste sur Ubuntu 22.04, 24.04 et 26.04 uniquement (ici : ${PRETTY_NAME:-inconnu})."
    read -rp "Continuer quand meme ? [o/N] " reponse
    [[ $reponse =~ ^[oO]$ ]] || exit 1
fi

# L'application exige PHP 8.4 ou plus recent.
# - Ubuntu 26.04 fournit PHP 8.5 dans ses propres depots : rien d'autre a ajouter.
# - Ubuntu 22.04 / 24.04 fournissent PHP 8.1 / 8.3, trop anciens : PHP 8.4 vient du depot ppa:ondrej/php.
if [[ ${VERSION_ID:-} == 26.04 ]]; then
    PHP_VERSION=8.5
    DEPOT_PHP=
else
    PHP_VERSION=8.4
    DEPOT_PHP=ppa:ondrej/php
fi

# --- Questions ---------------------------------------------------------------

IP_PAR_DEFAUT=$(hostname -I | awk '{print $1}')
echo "Nom ou adresse IP par lequel les collegues ouvriront le site"
echo "(ex. stock.mondomaine.local une fois le DNS cree, sinon l'adresse IP de la VM)."
read -rp "Nom du site [$IP_PAR_DEFAUT] : " NOM_SITE
NOM_SITE=${NOM_SITE:-$IP_PAR_DEFAUT}
[[ $NOM_SITE =~ ^[A-Za-z0-9.-]+$ ]] || erreur "nom invalide : $NOM_SITE"

# Comptes administrateurs (au moins un) : email, prenom et nom, dans trois tableaux paralleles.
ADMIN_EMAILS=() ADMIN_PRENOMS=() ADMIN_NOMS=()
while :; do
    echo
    echo "Compte administrateur numero $(( ${#ADMIN_EMAILS[@]} + 1 )) (son mot de passe sera genere et affiche a la fin)."
    read -rp "Email : " email
    [[ $email =~ ^[^@[:space:]]+@[^@[:space:]]+$ ]] || erreur "email invalide : $email"
    for deja in "${ADMIN_EMAILS[@]}"; do
        [[ $deja != "$email" ]] || erreur "email deja saisi : $email"
    done
    read -rp "Prenom : " prenom
    read -rp "Nom : " nom
    ADMIN_EMAILS+=("$email") ADMIN_PRENOMS+=("${prenom:-Admin}") ADMIN_NOMS+=("${nom:-Principal}")
    read -rp "Ajouter un autre administrateur ? [o/N] " reponse
    [[ $reponse =~ ^[oO]$ ]] || break
done

: >"$JOURNAL"
chmod 600 "$JOURNAL"

# --- Paquets -----------------------------------------------------------------

etape "[1/8] Paquets systeme (Apache, PHP $PHP_VERSION, MariaDB) - quelques minutes"
export DEBIAN_FRONTEND=noninteractive
apt-get update >>"$JOURNAL" 2>&1
if [[ -n $DEPOT_PHP ]]; then
    {
        apt-get install -y software-properties-common ca-certificates
        LC_ALL=C.UTF-8 add-apt-repository -y "$DEPOT_PHP"
        apt-get update
    } >>"$JOURNAL" 2>&1
fi
PAQUETS_PHP=()
for ext in fpm cli mysql zip gd intl bcmath mbstring xml curl; do
    PAQUETS_PHP+=("php$PHP_VERSION-$ext")
done
# Depuis PHP 8.5, opcache est integre a PHP : plus de paquet separe.
[[ $PHP_VERSION != 8.4 ]] || PAQUETS_PHP+=("php$PHP_VERSION-opcache")
apt-get install -y apache2 mariadb-server mariadb-client rsync unzip ufw openssl "${PAQUETS_PHP[@]}" >>"$JOURNAL" 2>&1
# Un depot tiers peut installer d'autres versions de PHP en dependance : on force la bonne.
update-alternatives --set php "/usr/bin/php$PHP_VERSION" >>"$JOURNAL" 2>&1

for sapi in fpm cli; do
    install -m 644 "$SOURCE/php-gestion-stock.ini" "/etc/php/$PHP_VERSION/$sapi/conf.d/99-gestion-stock.ini"
done
systemctl enable --now "php$PHP_VERSION-fpm" mariadb apache2 >>"$JOURNAL" 2>&1
systemctl restart "php$PHP_VERSION-fpm"

# --- Base de donnees ---------------------------------------------------------

etape "[2/8] Base de donnees"
# Par defaut sur Ubuntu, MariaDB n'ecoute que sur 127.0.0.1 et root se connecte par le socket local.
DB_PASSWORD=$(openssl rand -hex 16)
mariadb <<SQL
CREATE DATABASE IF NOT EXISTS gestion_stock CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS gestion_stock_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'laravel'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
CREATE USER IF NOT EXISTS 'laravel'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER 'laravel'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER 'laravel'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON gestion_stock.* TO 'laravel'@'localhost';
GRANT ALL PRIVILEGES ON gestion_stock.* TO 'laravel'@'127.0.0.1';
GRANT ALL PRIVILEGES ON gestion_stock_test.* TO 'laravel'@'localhost';
GRANT ALL PRIVILEGES ON gestion_stock_test.* TO 'laravel'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

# --- Application -------------------------------------------------------------

etape "[3/8] Copie de l'application dans $DEST"
mkdir -p "$DEST"
rsync -a --delete "$SOURCE/app/" "$DEST/"
chown -R root:root "$DEST"
chown -R www-data:www-data "$DEST/storage" "$DEST/bootstrap/cache"

etape "[4/8] Configuration (.env, cle de chiffrement)"
sed -e "s|__APP_URL__|http://$NOM_SITE|" -e "s|__DB_PASSWORD__|$DB_PASSWORD|" \
    "$SOURCE/env.production" >"$DEST/.env"
chown root:www-data "$DEST/.env"
chmod 640 "$DEST/.env"
(cd "$DEST" && php artisan key:generate --force >>"$JOURNAL" 2>&1)

etape "[5/8] Creation des tables (sans comptes de demonstration)"
artisan migrate --force >>"$JOURNAL" 2>&1
artisan optimize >>"$JOURNAL" 2>&1

# --- Serveur web, planificateur, pare-feu -------------------------------------

etape "[6/8] Site Apache"
sed -e "s|__SERVER_NAME__|$NOM_SITE|" -e "s|__PHP_VERSION__|$PHP_VERSION|" \
    "$SOURCE/gestion-stock.conf" >/etc/apache2/sites-available/gestion-stock.conf
a2enmod proxy_fcgi setenvif rewrite >>"$JOURNAL" 2>&1
a2dissite 000-default >>"$JOURNAL" 2>&1 || true
a2ensite gestion-stock >>"$JOURNAL" 2>&1
apache2ctl configtest >>"$JOURNAL" 2>&1
systemctl restart apache2

etape "[7/8] Planificateur (sauvegarde automatique de 2h)"
cat >/etc/cron.d/gestion-stock <<CRON
# Planificateur Laravel de Gestion Stock Relais (sauvegarde de la base chaque nuit a 2h).
SHELL=/bin/sh
PATH=/usr/local/bin:/usr/bin:/bin
* * * * * www-data cd $DEST && php artisan schedule:run >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/gestion-stock

etape "[8/8] Pare-feu (port 80 et SSH uniquement)"
{
    ufw allow 22/tcp
    ufw allow 80/tcp
    ufw --force enable
} >>"$JOURNAL" 2>&1

# --- Comptes administrateurs -------------------------------------------------

# Sortie affichee a l'ecran seulement (pas dans le journal) : elle contient les mots de passe.
echo
for i in "${!ADMIN_EMAILS[@]}"; do
    artisan app:create-admin "${ADMIN_EMAILS[$i]}" --prenom="${ADMIN_PRENOMS[$i]}" --nom="${ADMIN_NOMS[$i]}"
done

trap - ERR
cat <<FIN

================================================================
  Gestion Stock Relais est installe (PHP $PHP_VERSION).

  Adresse du site : http://$NOM_SITE
  Connexion       : chaque administrateur avec son email et le mot de
                    passe affiche ci-dessus (a noter maintenant, puis
                    a changer dans "Profil").

  Tout redemarre automatiquement avec la VM.
  Journal d'installation : $JOURNAL
================================================================
FIN
