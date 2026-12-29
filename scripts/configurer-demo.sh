#!/bin/bash
# Écrit le .env.local d'une instance de DÉMO, sur le serveur : scripts/configurer-demo.sh <dossier api de la démo>
# Rien n'est écrit en dur : l'adresse et la base sont demandées, les mots de passe aussi (en masqué, jamais affichés).
set -euo pipefail
[ $# -eq 1 ] && [ -f "$1/bin/console" ] || { echo "Usage : $0 <dossier api de la démo>"; exit 1; }
cd "$1"
ENV_FILE="$PWD/.env.local"
if [ -e "$ENV_FILE" ]; then
  read -rp "$ENV_FILE existe déjà. Le remplacer ? (oui/non) " REP; [ "$REP" = "oui" ] || exit 1
fi

read -rp "Domaine du site (sans https://) : " HOST
read -rp "Serveur de base de données : " DB_HOST
read -rp "Nom de la base de démo : " DB_NAME
read -rp "Utilisateur réservé à la démo (aucun accès à la base de l'application) : " DB_USER
read -rsp "Mot de passe de l'utilisateur $DB_USER (celui choisi dans l'admin, masqué) : " DB_PASS; echo
read -rsp "Mot de passe du compte de démo, pour les visiteurs (10 caractères min., masqué) : " DEMO_PASS; echo
read -rsp "Confirmez-le : " DEMO_PASS2; echo
[ "$DEMO_PASS" = "$DEMO_PASS2" ] || { echo "Les deux mots de passe sont différents."; exit 1; }
[ ${#DEMO_PASS} -ge 10 ] || { echo "Mot de passe de démo trop court."; exit 1; }

VERSION=$(DB_HOST="$DB_HOST" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" php -r '
  try { $p = new PDO("mysql:host=".getenv("DB_HOST").";dbname=".getenv("DB_NAME"), getenv("DB_USER"), getenv("DB_PASS"));
        echo $p->query("select version()")->fetchColumn(); }
  catch (Throwable $e) { fwrite(STDERR, "Connexion impossible : ".$e->getMessage()."\n"); exit(1); }')
case "$VERSION" in *MariaDB*) SV="$(echo "$VERSION" | grep -oE '^[0-9]+\.[0-9]+\.[0-9]+')-MariaDB";; *) SV="$(echo "$VERSION" | grep -oE '^[0-9]+\.[0-9]+\.[0-9]+')";; esac
ENC_PASS=$(DB_PASS="$DB_PASS" php -r 'echo rawurlencode(getenv("DB_PASS"));')
HOST_RE=$(printf '%s' "$HOST" | sed 's/\./\\\\./g')

umask 077
cat > "$ENV_FILE" <<CONF
APP_ENV=prod
APP_DEBUG=0
APP_DEMO=1
APP_SECRET=$(openssl rand -hex 16)
JWT_PASSPHRASE=$(openssl rand -hex 32)
DEFAULT_URI=https://${HOST}/demo
CORS_ALLOW_ORIGIN='^https://${HOST_RE}\$'
DATABASE_URL="mysql://${DB_USER}:${ENC_PASS}@${DB_HOST}:3306/${DB_NAME}?serverVersion=${SV}&charset=utf8mb4"
DEMO_EMAIL=demo@planning.test
DEMO_PASSWORD="${DEMO_PASS}"
CONF
chmod 600 "$ENV_FILE"
echo "OK : .env.local de la démo écrit (base $DB_NAME, serveur $SV)."
