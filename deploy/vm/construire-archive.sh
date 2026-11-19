#!/usr/bin/env bash
# Construit dist/GestionStock-vm-<date>.tar.gz : l'application prete a l'emploi (vendor/, public/build/)
# + les scripts d'installation et de mise a jour de la VM Ubuntu. La meme archive sert a
# la premiere installation (installer.sh) et aux mises a jour (mettre-a-jour.sh).
#
# Usage (depuis la racine du projet, sur Linux) : deploy/vm/construire-archive.sh
# Prerequis : docker, npm, git, tar.

set -euo pipefail

RACINE=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
SOURCES=$RACINE/deploy/vm
DIST=$RACINE/dist
NOM=GestionStock-vm
ARCHIVE_DIR=$DIST/$NOM

rm -rf "$ARCHIVE_DIR"
mkdir -p "$DIST"

# Sources, assets compiles et dependances PHP --no-dev (partage avec deploy/windows/).
"$RACINE/deploy/commun/preparer-app.sh" "$ARCHIVE_DIR/app"

printf '\n==> %s\n' "Scripts de la VM"
install -m 755 "$SOURCES/installer.sh" "$SOURCES/mettre-a-jour.sh" "$ARCHIVE_DIR/"
install -m 644 "$SOURCES/env.production" "$SOURCES/gestion-stock.conf" \
               "$SOURCES/php-gestion-stock.ini" "$SOURCES/LISEZMOI.md" "$ARCHIVE_DIR/"
# Version embarquee dans l'appli (/var/www/gestion-stock/VERSION), pour savoir ce qui tourne sur la VM.
git -C "$RACINE" describe --always --dirty >"$ARCHIVE_DIR/app/VERSION"

printf '\n==> %s\n' "Archive"
ARCHIVE=$DIST/$NOM-$(date +%Y-%m-%d).tar.gz
tar -C "$DIST" --owner=0 --group=0 -czf "$ARCHIVE" "$NOM"
echo "Archive prete : $ARCHIVE ($(du -h "$ARCHIVE" | cut -f1))"
