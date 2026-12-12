#!/usr/bin/env bash
set -euo pipefail
container="${1:?Usage: bash scripts/connect-odoo-network.sh ODOO_CONTAINER}"
network=sharenetwork
docker inspect --type container "$container" >/dev/null
if ! docker network inspect "$network" >/dev/null 2>&1; then
  docker network create --driver bridge "$network"
fi
driver="$(docker network inspect --format '{{.Driver}}' "$network")"
[[ "$driver" == bridge ]] || { echo 'Expected a local bridge sharenetwork.' >&2; exit 1; }
connected="$(docker inspect --format '{{if index .NetworkSettings.Networks "sharenetwork"}}yes{{end}}' "$container")"
if [[ "$connected" == yes ]]; then
  aliases="$(docker inspect --format '{{range (index .NetworkSettings.Networks "sharenetwork").Aliases}}{{println .}}{{end}}' "$container")"
  if ! printf '%s\n' "$aliases" | grep -qx odoo; then
    echo 'Odoo is connected but has no odoo alias. Use its existing DNS name in n8n Credentials, or reconnect with --alias odoo during maintenance.' >&2
    exit 1
  fi
  echo 'Odoo is already connected to sharenetwork with alias odoo.'
else
  # Do not reuse the same alias for another Odoo container on this network.
  for member in $(docker network inspect --format '{{range $id, $c := .Containers}}{{println $id}}{{end}}' "$network"); do
    aliases="$(docker inspect --format '{{range (index .NetworkSettings.Networks "sharenetwork").Aliases}}{{println .}}{{end}}' "$member")"
    if printf '%s\n' "$aliases" | grep -qx odoo; then
      echo 'Alias odoo is already assigned to another container. Resolve the collision first.' >&2
      exit 1
    fi
  done
  docker network connect --alias odoo "$network" "$container"
  echo 'Connected Odoo. Its other network connections are unchanged.'
fi
