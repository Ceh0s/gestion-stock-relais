#!/usr/bin/env bash
# Prepare dans <dossier> une copie de l'application prete pour la production :
# sources (fichiers suivis par git + non ignores), assets compiles, dependances PHP --no-dev.
# Utilise par deploy/windows/construire-pack.sh et deploy/vm/construire-archive.sh.
#
# Usage (depuis n'importe ou, sur Linux) : deploy/commun/preparer-app.sh <dossier>
# Prerequis : git, docker (conteneur "app" du projet), npm.

set -euo pipefail

if [[ $# -ne 1 ]]; then
    echo "Usage : $0 <dossier cible>" >&2
    exit 1
fi

RACINE=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
CIBLE=$(realpath -m "$1")

etape() { printf '\n==> %s\n' "$*"; }

rm -rf "$CIBLE"
mkdir -p "$CIBLE"

etape "Copie des sources (fichiers suivis par git + non ignores)"
cd "$RACINE"
git ls-files -z --cached --others --exclude-standard \
    | tar --null --ignore-failed-read -T - -cf - 2>/dev/null \
    | tar -xf - -C "$CIBLE"
# Outils de developpement et de deploiement inutiles sur le serveur.
rm -rf "$CIBLE"/{tests,docker,deploy,.github,.claude} \
       "$CIBLE"/{docker-compose.yml,phpunit.xml,AGENTS.md,CLAUDE.md,.editorconfig,.env.example} \
       "$CIBLE"/{package.json,package-lock.json,.npmrc,vite.config.js,tailwind.config.js,postcss.config.js}

etape "Build des assets (Vite)"
npm ci --no-audit --no-fund
npm run build
rm -rf "$CIBLE/public/build"
cp -r "$RACINE/public/build" "$CIBLE/public/build"

etape "Dependances PHP de production (composer, dans le conteneur Docker)"
docker compose run --rm --no-deps -T -v "$CIBLE:/cible" -w /cible app \
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress
# Les fichiers crees par le conteneur appartiennent a root : on les recupere.
docker run --rm -v "$CIBLE:/cible" alpine chown -R "$(id -u):$(id -g)" /cible
