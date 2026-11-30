# shellcheck shell=bash
# Liste unique des paquets systeme de Gestion Stock Relais, chargee (source) par :
# - installer.sh, sur la VM ;
# - telecharger-paquets.sh, sur le PC de developpement, pour les embarquer dans l'archive hors-ligne.
#
# definir_paquets <version Ubuntu> remplit PHP_VERSION, DEPOT_PHP (vide si inutile) et PAQUETS.
#
# L'application exige PHP 8.4 ou plus recent.
# - Ubuntu 26.04 fournit PHP 8.5 dans ses propres depots : rien d'autre a ajouter.
# - Ubuntu 22.04 / 24.04 fournissent PHP 8.1 / 8.3, trop anciens : PHP 8.4 vient du depot ppa:ondrej/php.

# shellcheck disable=SC2034  # variables utilisees par les scripts qui chargent ce fichier
definir_paquets() {
    local ext
    if [[ $1 == 26.04 ]]; then
        PHP_VERSION=8.5
        DEPOT_PHP=
    else
        PHP_VERSION=8.4
        DEPOT_PHP=ppa:ondrej/php
    fi
    PAQUETS=(apache2 mariadb-server mariadb-client rsync unzip ufw openssl cron)
    for ext in fpm cli mysql zip gd intl bcmath mbstring xml curl; do
        PAQUETS+=("php$PHP_VERSION-$ext")
    done
    # Depuis PHP 8.5, opcache est integre a PHP : plus de paquet separe.
    [[ $PHP_VERSION != 8.4 ]] || PAQUETS+=("php$PHP_VERSION-opcache")
}
