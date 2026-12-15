#!/bin/bash
# Vérification complète en local (la même que sur GitHub) : tests, audits des dépendances, secrets.
set -euo pipefail
cd "$(dirname "$0")/.."
echo "== API : tests";            (cd api && php bin/phpunit)
echo "== API : dépendances";      (cd api && ../composer.sh audit)
echo "== Application : tests";    npm --prefix web test -- --watch=false
echo "== Application : dépendances"; npm --prefix web audit --audit-level=moderate
if command -v gitleaks >/dev/null; then
  echo "== Secrets dans l'historique git"; gitleaks git . --redact --no-banner
else
  echo "== gitleaks absent : recherche de secrets non faite (brew install gitleaks)"
fi
echo "Tout est vert."
