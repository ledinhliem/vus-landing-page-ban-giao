#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
[[ -f .env.integration ]] || { echo 'Create .env.integration first; see deploy/README.md.' >&2; exit 1; }
if grep -q 'REPLACE_' .env.integration; then
  echo 'Replace placeholders in .env.integration before deployment.' >&2
  exit 1
fi
docker compose version >/dev/null
bash scripts/connect-odoo-network.sh "${1:?Usage: bash scripts/deploy-integration.sh ODOO_CONTAINER}"
compose=(docker compose --env-file .env.integration -f compose.integration.yml)
"${compose[@]}" config --quiet
"${compose[@]}" pull
"${compose[@]}" up -d --wait --wait-timeout 180
"${compose[@]}" ps
echo 'Next: install WordPress, activate theme/plugin, import workflows, select credentials and publish. See deploy/README.md.'
