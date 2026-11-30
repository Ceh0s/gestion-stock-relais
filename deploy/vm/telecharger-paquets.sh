#!/usr/bin/env bash
# Telecharge dans <dossier> tous les paquets .deb necessaires a installer.sh, sous forme de mini-depot apt
# utilisable sans Internet. A lancer sur le PC de developpement (appele par construire-archive.sh --hors-ligne).
# Les .deb sont gardes dans dist/cache/, pour ne pas tout retelecharger a chaque construction.
#
# Usage : deploy/vm/telecharger-paquets.sh <22.04|24.04|26.04> <dossier cible>
# Prerequis : docker, Internet.

set -euo pipefail

if [[ $# -ne 2 || ! $1 =~ ^(22\.04|24\.04|26\.04)$ ]]; then
    echo "Usage : $0 <22.04|24.04|26.04> <dossier cible>" >&2
    exit 1
fi

ICI=$(cd "$(dirname "$0")" && pwd)
VERSION=$1
CIBLE=$(realpath -m "$2")
CACHE=$(realpath -m "$ICI/../../dist/cache/paquets-ubuntu-$VERSION")

# shellcheck source=deploy/vm/paquets.sh
. "$ICI/paquets.sh"
definir_paquets "$VERSION"

rm -rf "$CIBLE"
mkdir -p "$CIBLE" "$CACHE"

docker pull -q "ubuntu:$VERSION" >/dev/null
docker run --rm -i --platform linux/amd64 -v "$CIBLE:/cible" -v "$CACHE:/cache" \
    -e DEPOT_PHP="$DEPOT_PHP" -e PAQUETS="${PAQUETS[*]}" -e VERSION="$VERSION" -e PROPRIETAIRE="$(id -u):$(id -g)" \
    "ubuntu:$VERSION" bash -s <<'CONTENEUR'
set -euo pipefail
trap 'chown -R "$PROPRIETAIRE" /cible /cache' EXIT
export DEBIAN_FRONTEND=noninteractive LC_ALL=C.UTF-8
echo 'Acquire::Retries "5";' >/etc/apt/apt.conf.d/99reprises
silencieux() { "$@" >/tmp/sortie 2>&1 || { cat /tmp/sortie >&2; return 1; }; }

silencieux apt-get update
silencieux apt-get install -y apt-utils ca-certificates
if [[ -n $DEPOT_PHP ]]; then
    silencieux apt-get install -y software-properties-common
    silencieux add-apt-repository -y "$DEPOT_PHP"
    silencieux apt-get update
fi

# Etat dpkg vide = "rien n'est installe" : apt telecharge toute la chaine de dependances, sans supposer
# que la VM possede deja tel ou tel paquet. apt verifie ici les signatures des depots.
# Les metapaquets ubuntu-* ne servent pas a l'application : si un paquet du systeme de la VM doit monter de version,
# ceux qui doivent avancer avec lui (libc6 et locales, systemd et libsystemd0...) sont ainsi aussi dans l'archive.
: >/tmp/etat-vide
mkdir -p /cache/partial /tmp/rien/partial
chown _apt /cache/partial
read -ra paquets <<<"$PAQUETS"
commande=(apt-get install -y -qq -o Dir::State::status=/tmp/etat-vide "${paquets[@]}" ubuntu-minimal ubuntu-standard ubuntu-server)
# Noms des fichiers exactement necessaires (le cache peut contenir d'anciennes versions).
"${commande[@]}" -o Dir::Cache::archives=/tmp/rien --print-uris | awk '/^\x27/ {print $2}' >/tmp/fichiers
silencieux "${commande[@]}" -o Dir::Cache::archives=/cache --download-only

[[ -s /tmp/fichiers ]]
while read -r fichier; do cp "/cache/$fichier" /cible/; done </tmp/fichiers
cd /cible
# Index du mini-depot (avec les empreintes SHA256, que apt controle a l'installation).
apt-ftparchive packages . >Packages
echo "$VERSION $(dpkg --print-architecture)" >UBUNTU
CONTENEUR

echo "Paquets Ubuntu $VERSION : $(find "$CIBLE" -name '*.deb' | wc -l) fichiers, $(du -sh "$CIBLE" | cut -f1)"
