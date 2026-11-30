#!/usr/bin/env bash
# Desinstalle Gestion Stock Relais de la VM (site, base, Apache, PHP, MariaDB), pour le reinstaller ensuite.
# Rien n'est efface sans copie : les donnees sont mises de cote dans /var/backups/gestion-stock/<date>/,
# dossier a donner ensuite a : sudo ./installer.sh --restaurer <dossier>
#
# Usage, dans le dossier de l'archive extraite, sur la VM :
#   sudo ./desinstaller.sh
#
# Ne necessite pas Internet. Garde le pare-feu (ufw), SSH et les depots apt de la VM.

set -euo pipefail

DEST=/var/www/gestion-stock
REPRISE=/var/backups/gestion-stock/$(date +%Y-%m-%d_%H-%M-%S)
JOURNAL=/var/log/gestion-stock-desinstallation.log

etape() { printf '\n==> %s\n' "$*"; }
erreur() { printf '\nERREUR : %s\n' "$*" >&2; exit 1; }
artisan() { (cd "$DEST" && sudo -u www-data php artisan "$@"); }

# --- Verifications -----------------------------------------------------------

[[ $EUID -eq 0 ]] || erreur "lancer ce script en root : sudo ./desinstaller.sh"
[[ -f $DEST/.env ]] || erreur "application non installee dans $DEST : rien a desinstaller."
mariadb -e 'SELECT 1' >/dev/null || erreur "MariaDB ne repond pas : impossible de sauvegarder la base avant de desinstaller."

# Cette VM doit etre dediee a l'application : on refuse de retirer MariaDB ou Apache s'ils servent a autre chose.
AUTRES_BASES=$(mariadb -N -e 'SHOW DATABASES' \
    | grep -vxE 'gestion_stock|gestion_stock_test|mysql|information_schema|performance_schema|sys' || true)
[[ -z $AUTRES_BASES ]] || erreur "MariaDB contient d'autres bases, desinstallation refusee : ${AUTRES_BASES//$'\n'/ }"
AUTRES_SITES=$(find /etc/apache2/sites-enabled -name '*.conf' ! -name gestion-stock.conf ! -name 000-default.conf -printf '%f ')
[[ -z $AUTRES_SITES ]] || erreur "Apache sert d'autres sites, desinstallation refusee : $AUTRES_SITES"

mapfile -t PAQUETS < <(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n' \
    | awk '$1 !~ /^un/ && $2 ~ /^(apache2($|-)|php[0-9]+\.[0-9]+(-|$)|php-common$|mariadb-|galera-|mysql-common$)/ {print $2}')

echo "Seront retires de cette VM :"
echo "  - le site ($DEST) et sa base de donnees ;"
echo "  - ${#PAQUETS[@]} paquets : ${PAQUETS[*]}"
echo
echo "Les donnees seront d'abord mises de cote dans $REPRISE"
echo "Conseil : creer un point de controle Hyper-V de la VM avant de continuer."
echo
read -rp "Taper DESINSTALLER pour continuer : " reponse
[[ $reponse == DESINSTALLER ]] || erreur "annule, rien n'a ete modifie."

: >"$JOURNAL"
chmod 600 "$JOURNAL"

# --- Sauvegarde verifiee -----------------------------------------------------

abandonner() { artisan up || true; erreur "$* Desinstallation annulee, le site est remis en ligne."; }

etape "[1/4] Sauvegarde de la base, et verification qu'elle se restaure"
artisan down --retry=60
artisan sauvegarde:creer || abandonner "la sauvegarde a echoue."
artisan sauvegarde:verifier || abandonner "la sauvegarde ne se restaure pas correctement."

SAUVEGARDES=$DEST/storage/app/private/sauvegardes
# Noms horodates : le dernier par ordre alphabetique est le plus recent, celui qui vient d'etre verifie.
DERNIERE=$(find "$SAUVEGARDES" -name 'gestion_stock_*.sql.gz' | sort | tail -n 1)
[[ -n $DERNIERE ]] || abandonner "fichier de sauvegarde introuvable dans $SAUVEGARDES."

(umask 077 && mkdir -p "$REPRISE")
chmod 700 /var/backups/gestion-stock
{ cp "$DERNIERE" "$REPRISE/base.sql.gz" && cp -a "$SAUVEGARDES" "$REPRISE/sauvegardes" \
    && gzip -t "$REPRISE/base.sql.gz" && cmp "$DERNIERE" "$REPRISE/base.sql.gz"; } \
    || abandonner "la copie de la sauvegarde a echoue."

# --- Retrait -----------------------------------------------------------------

trap 'printf "\nERREUR pendant la desinstallation (ligne %s). Detail dans %s\nLes donnees sont dans %s\n" "$LINENO" "$JOURNAL" "$REPRISE" >&2' ERR

etape "[2/4] Arret des services"
rm -f /etc/cron.d/gestion-stock
PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
systemctl stop apache2 "php$PHP_VERSION-fpm" mariadb

etape "[3/4] Mise de cote du site et des fichiers bruts de la base"
mv "$DEST" "$REPRISE/site"
[[ ! -d $DEST.precedent ]] || mv "$DEST.precedent" "$REPRISE/site.precedent"
mv /var/lib/mysql "$REPRISE/mysql"
rm -f /etc/apache2/sites-enabled/gestion-stock.conf /etc/apache2/sites-available/gestion-stock.conf
rm -f /etc/php/"$PHP_VERSION"/{fpm,cli}/conf.d/99-gestion-stock.ini

etape "[4/4] Retrait des paquets (Apache, PHP, MariaDB)"
export DEBIAN_FRONTEND=noninteractive
apt-get -o DPkg::Lock::Timeout=300 purge -y "${PAQUETS[@]}" >>"$JOURNAL" 2>&1

trap - ERR
cat <<FIN

================================================================
  Gestion Stock Relais est desinstalle.
  Donnees mises de cote : $REPRISE

  Pour reinstaller en reprenant ces donnees :
    sudo ./installer.sh --restaurer $REPRISE
================================================================
FIN
