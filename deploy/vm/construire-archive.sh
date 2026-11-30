#!/usr/bin/env bash
# Construit l'archive de la VM : l'application prete a l'emploi (vendor/, public/build/)
# + les scripts d'installation, de mise a jour et de desinstallation.
#
# Usage (depuis la racine du projet, sur Linux) :
#   deploy/vm/construire-archive.sh
#       -> dist/GestionStock-vm-<date>.tar.gz
#       Archive legere : mises a jour (mettre-a-jour.sh), ou installation d'une VM qui a Internet.
#   deploy/vm/construire-archive.sh --hors-ligne 22.04 26.04
#       -> dist/GestionStock-vm-hors-ligne-ubuntu<version>-<date>.tar.gz, une par version d'Ubuntu
#       La meme chose + les paquets systeme (.deb) : installation sans aucun acces a Internet.
#
# Prerequis : docker, npm, git, tar, Internet.

set -euo pipefail

RACINE=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
SOURCES=$RACINE/deploy/vm
DIST=$RACINE/dist
NOM=GestionStock-vm
ARCHIVE_DIR=$DIST/$NOM
DATE=$(date +%Y-%m-%d)

VERSIONS=()
if [[ $# -gt 0 ]]; then
    if [[ $1 != --hors-ligne || $# -lt 2 ]]; then
        echo "Usage : $0 [--hors-ligne <version Ubuntu>...]   (ex. $0 --hors-ligne 22.04 26.04)" >&2
        exit 1
    fi
    VERSIONS=("${@:2}")
fi

etape() { printf '\n==> %s\n' "$*"; }

# L'empreinte permet de verifier sur la VM que la copie est intacte (sha256sum -c).
archiver() {
    tar -C "$DIST" --owner=0 --group=0 -czf "$DIST/$1" "$NOM"
    (cd "$DIST" && sha256sum "$1" >"$1.sha256")
    echo "Archive prete : $DIST/$1 ($(du -h "$DIST/$1" | cut -f1))"
}

rm -rf "$ARCHIVE_DIR"
mkdir -p "$DIST"

# Sources, assets compiles et dependances PHP --no-dev (partage avec deploy/windows/).
"$RACINE/deploy/commun/preparer-app.sh" "$ARCHIVE_DIR/app"

etape "Scripts de la VM"
install -m 755 "$SOURCES/installer.sh" "$SOURCES/mettre-a-jour.sh" "$SOURCES/desinstaller.sh" "$ARCHIVE_DIR/"
install -m 644 "$SOURCES/paquets.sh" "$SOURCES/env.production" "$SOURCES/gestion-stock.conf" \
               "$SOURCES/php-gestion-stock.ini" "$SOURCES/LISEZMOI.md" "$ARCHIVE_DIR/"
# Version embarquee dans l'appli (/var/www/gestion-stock/VERSION), pour savoir ce qui tourne sur la VM.
git -C "$RACINE" describe --always --dirty >"$ARCHIVE_DIR/app/VERSION"

if [[ ${#VERSIONS[@]} -eq 0 ]]; then
    etape "Archive"
    archiver "$NOM-$DATE.tar.gz"
fi
for version in "${VERSIONS[@]}"; do
    etape "Paquets systeme pour Ubuntu $version"
    "$SOURCES/telecharger-paquets.sh" "$version" "$ARCHIVE_DIR/paquets"
    etape "Archive hors-ligne pour Ubuntu $version"
    archiver "$NOM-hors-ligne-ubuntu$version-$DATE.tar.gz"
    rm -rf "$ARCHIVE_DIR/paquets"
done
