#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
# Unique, disposable project. Never target the historical ExecKernel project.
project="execkernel-showcase-prep-$(id -u)-$$"
test -s .artifacts/release.env || { echo "Run infrastructure/scripts/prepare-release.sh first" >&2; exit 2; }
core="$(git rev-parse --show-toplevel)"
api="$(realpath "${1:-$core/../execkernel-api-public-prep}")"
python3 infrastructure/scripts/release_metadata.py check-env "$api"
set -a
source .artifacts/release.env
set +a
compose=(docker compose --env-file .artifacts/release.env -p "$project" -f compose.smoke.yaml --profile smoke)
cleanup() { "${compose[@]}" down -v --remove-orphans >/dev/null; }
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build php-smoke js-smoke
"${compose[@]}" up -d --wait api-web
# The initializer must reuse the same token. Compare in memory without printing it.
before="$("${compose[@]}" exec -T api php -r 'echo hash_file("sha256", "/run/showcase/api-token");')"
"${compose[@]}" run --rm --no-deps init-token
after="$("${compose[@]}" exec -T api php -r 'echo hash_file("sha256", "/run/showcase/api-token");')"
test -n "$before" && test "$before" = "$after"
unset before after
"${compose[@]}" run --rm --no-deps php-smoke
"${compose[@]}" run --rm --no-deps js-smoke
echo PREP_SMOKE_PASS
