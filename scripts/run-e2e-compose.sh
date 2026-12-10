#!/usr/bin/env bash
# Runs Playwright on the host against the compose `e2e` service, for hosts without PHP.
set -uo pipefail

cd "$(dirname "$0")/.."

if command -v docker >/dev/null 2>&1; then
    compose=(docker compose --profile e2e)
else
    compose=(podman compose --profile e2e)
fi

cleanup() {
    "${compose[@]}" rm --stop --force e2e
}
trap cleanup EXIT

npm run build || exit $?
"${compose[@]}" up --detach --wait --force-recreate e2e || { "${compose[@]}" logs e2e; exit 1; }

E2E_PHP="${compose[*]} exec -T e2e php" PLAYWRIGHT_EXTERNAL_SERVER=1 npx playwright test "$@"
