#!/usr/bin/env bash
# Construit dist/GestionStock-<date>.zip : un pack Windows autonome (PHP + MariaDB + appli)
# a copier sur le PC serveur. Tout est telecharge ICI, a la construction : le PC Windows
# n'a besoin d'aucun acces Internet.
#
# Usage (depuis la racine du projet, sur Linux) : deploy/windows/construire-pack.sh
# Prerequis : docker, npm, curl, python3, zip, unzip, sha256sum.

set -euo pipefail

PHP_BRANCHE=8.4        # derniere version 8.4 publiee pour Windows (NTS x64)
MARIADB_BRANCHE=11.4   # branche LTS de MariaDB
VC_REDIST_URL=https://aka.ms/vs/17/release/vc_redist.x64.exe

RACINE=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
SOURCES=$RACINE/deploy/windows
DIST=$RACINE/dist
CACHE=$DIST/cache
PACK=$DIST/GestionStock

etape() { printf '\n==> %s\n' "$*"; }

# Telecharge $1 vers $2 (sauf s'il est deja en cache) et verifie son SHA-256 ($3, optionnel).
telecharger() {
    local url=$1 fichier=$2 sha=${3:-}
    if [[ ! -f $fichier ]]; then
        curl -fL --retry 3 -o "$fichier.part" "$url"
        mv "$fichier.part" "$fichier"
    fi
    if [[ -n $sha ]] && ! echo "$sha  $fichier" | sha256sum -c --quiet -; then
        rm -f "$fichier"
        echo "Somme SHA-256 invalide pour $url" >&2
        exit 1
    fi
}

# Retire le dossier racine unique d'une archive zip extraite dans $2.
extraire_zip() {
    local zip=$1 cible=$2 tmp
    tmp=$(mktemp -d)
    unzip -q "$zip" -d "$tmp"
    shopt -s dotglob
    local contenu=("$tmp"/*)
    if [[ ${#contenu[@]} -eq 1 && -d ${contenu[0]} ]]; then
        mv "${contenu[0]}" "$cible"
    else
        mkdir -p "$cible" && mv "$tmp"/* "$cible"/
    fi
    shopt -u dotglob
    rm -rf "$tmp"
}

rm -rf "$PACK"
mkdir -p "$CACHE" "$PACK/app"

etape "Copie des sources (fichiers suivis par git + non ignores)"
cd "$RACINE"
git ls-files -z --cached --others --exclude-standard \
    | tar --null --ignore-failed-read -T - -cf - 2>/dev/null \
    | tar -xf - -C "$PACK/app"
# Outils de developpement et de deploiement inutiles sur le serveur.
rm -rf "$PACK/app"/{tests,docker,deploy,.github} \
       "$PACK/app"/{docker-compose.yml,phpunit.xml,AGENTS.md,CLAUDE.md,.editorconfig,.env.example} \
       "$PACK/app"/{package.json,package-lock.json,.npmrc,vite.config.js,tailwind.config.js,postcss.config.js}

etape "Build des assets (Vite)"
npm ci --no-audit --no-fund
npm run build
rm -rf "$PACK/app/public/build"
cp -r "$RACINE/public/build" "$PACK/app/public/build"

etape "Dependances PHP de production (composer, dans le conteneur Docker)"
docker compose run --rm --no-deps -T -v "$PACK/app:/pack" -w /pack app \
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress
# Les fichiers crees par le conteneur appartiennent a root : on les recupere.
docker run --rm -v "$PACK:/pack" alpine chown -R "$(id -u):$(id -g)" /pack

etape "PHP $PHP_BRANCHE pour Windows"
read -r PHP_ZIP PHP_SHA < <(curl -fsSL https://downloads.php.net/~windows/releases/releases.json | python3 -c "
import json, sys
v = json.load(sys.stdin)['$PHP_BRANCHE']['nts-vs17-x64']['zip']
print(v['path'], v['sha256'])")
echo "$PHP_ZIP"
telecharger "https://downloads.php.net/~windows/releases/$PHP_ZIP" "$CACHE/$PHP_ZIP" "$PHP_SHA"
mkdir -p "$PACK/php" && unzip -q "$CACHE/$PHP_ZIP" -d "$PACK/php"
cat "$PACK/php/php.ini-production" "$SOURCES/php-ajouts.ini" > "$PACK/php/php.ini"

etape "MariaDB $MARIADB_BRANCHE pour Windows"
read -r MDB_VERSION MDB_SHA < <(curl -fsSL "https://downloads.mariadb.org/rest-api/mariadb/$MARIADB_BRANCHE/latest/" | python3 -c "
import json, sys
releases = json.load(sys.stdin)['releases']
version = next(iter(releases))
zip = next(f for f in releases[version]['files'] if f['file_name'] == f'mariadb-{version}-winx64.zip')
print(version, zip['checksum']['sha256sum'])")
MDB_ZIP=mariadb-$MDB_VERSION-winx64.zip
echo "$MDB_ZIP"
telecharger "https://archive.mariadb.org/mariadb-$MDB_VERSION/winx64-packages/$MDB_ZIP" "$CACHE/$MDB_ZIP" "$MDB_SHA"
extraire_zip "$CACHE/$MDB_ZIP" "$PACK/mariadb"
# Fichiers de developpement et symboles de debogage : inutiles a l'execution.
rm -rf "$PACK/mariadb/include" "$PACK/mariadb/mysql-test" "$PACK/mariadb/sql-bench"
find "$PACK/mariadb" \( -name '*.pdb' -o -name '*.lib' \) -delete

etape "Runtime Microsoft Visual C++"
telecharger "$VC_REDIST_URL" "$CACHE/vc_redist.x64.exe"
cp "$CACHE/vc_redist.x64.exe" "$PACK/"

etape "Scripts d'installation"
mkdir -p "$PACK/outils"
cp "$SOURCES/outils/preparer-env.php" "$SOURCES/env.windows" "$PACK/outils/"
# Les .bat et le LISEZMOI doivent avoir des fins de ligne Windows (CRLF).
for f in INSTALLER.bat DEMARRER.bat ARRETER.bat LISEZMOI.txt; do
    sed 's/\r$//; s/$/\r/' "$SOURCES/$f" > "$PACK/$f"
done

etape "Archive zip"
ARCHIVE=$DIST/GestionStock-$(date +%Y-%m-%d).zip
rm -f "$ARCHIVE"
(cd "$DIST" && zip -qr9 "$ARCHIVE" GestionStock)
echo "Pack pret : $ARCHIVE ($(du -h "$ARCHIVE" | cut -f1))"
