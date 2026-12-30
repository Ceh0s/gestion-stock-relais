#!/usr/bin/env bash
# Met a jour Gestion Stock Relais avec la version contenue dans cette archive.
# Ne touche jamais a .env (configuration, mots de passe) ni a storage/ (journaux, sauvegardes).
#
# Usage, dans le dossier de la NOUVELLE archive extraite, sur la VM :
#   sudo ./mettre-a-jour.sh
#
# Ne necessite pas Internet.

set -euo pipefail

SOURCE=$(cd "$(dirname "$0")" && pwd)
DEST=/var/www/gestion-stock
PRECEDENT=/var/www/gestion-stock.precedent

etape() { printf '\n==> %s\n' "$*"; }
erreur() { printf '\nERREUR : %s\n' "$*" >&2; exit 1; }
artisan() { (cd "$DEST" && sudo -u www-data php artisan "$@"); }

[[ $EUID -eq 0 ]] || erreur "lancer ce script en root : sudo ./mettre-a-jour.sh"
[[ -f $DEST/.env ]] || erreur "application non installee dans $DEST : lancer d'abord ./installer.sh"
[[ -d $SOURCE/app && -f $SOURCE/app/artisan ]] || erreur "dossier app/ introuvable a cote du script (archive incomplete ?)."

# Version de PHP installee par installer.sh (8.4 sur Ubuntu 22.04/24.04, 8.5 sur 26.04).
PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
[[ -d /etc/php/$PHP_VERSION/fpm ]] || erreur "PHP-FPM $PHP_VERSION introuvable (/etc/php/$PHP_VERSION/fpm)."

etape "[1/6] Passage du site en maintenance"
artisan down --retry=60

etape "[2/6] Sauvegarde de la base avant mise a jour"
if ! artisan sauvegarde:creer; then
    artisan up
    erreur "la sauvegarde a echoue : mise a jour annulee, rien n'a ete modifie (site remis en ligne)."
fi

# A partir d'ici, en cas d'echec, le site reste en maintenance : on ne sert pas une version a moitie installee.
trap 'printf "\nERREUR pendant la mise a jour (ligne %s). Le site reste en MAINTENANCE.\nRetour arriere : voir LISEZMOI.md, section \"Revenir a la version precedente\".\n" "$LINENO" >&2' ERR

etape "[3/6] Copie de secours du code actuel dans $PRECEDENT"
rsync -a --delete --exclude=/storage/ "$DEST/" "$PRECEDENT/"

etape "[4/6] Installation du nouveau code (.env et storage/ conserves)"
rsync -a --delete --exclude=/.env --exclude=/storage/ "$SOURCE/app/" "$DEST/"
chown -R root:root "$DEST"
chown root:www-data "$DEST/.env"
chown -R www-data:www-data "$DEST/storage" "$DEST/bootstrap/cache"
for sapi in fpm cli; do
    install -m 644 "$SOURCE/php-gestion-stock.ini" "/etc/php/$PHP_VERSION/$sapi/conf.d/99-gestion-stock.ini"
done

# Taille maximale des envois : installer.sh a copie la configuration Apache, on n'y change que cette ligne.
CONF_APACHE=/etc/apache2/sites-available/gestion-stock.conf
LIMITE=$(grep -oE 'LimitRequestBody [0-9]+' "$SOURCE/gestion-stock.conf")
if [[ -f $CONF_APACHE ]] && ! grep -qw "$LIMITE" "$CONF_APACHE"; then
    sed -i -E "s/LimitRequestBody [0-9]+/$LIMITE/" "$CONF_APACHE"
    systemctl reload apache2
fi

etape "[5/6] Migrations de la base et caches"
artisan migrate --force
artisan optimize
# Vide le cache de code PHP (opcache) pour servir les nouveaux fichiers.
systemctl reload "php$PHP_VERSION-fpm"

etape "[6/6] Remise en ligne"
artisan up

trap - ERR
echo
echo "Mise a jour terminee."
