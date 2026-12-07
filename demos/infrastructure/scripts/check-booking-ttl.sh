#!/usr/bin/env bash
# Only a disposable, loopback-bound four-container project uses this short API storage TTL.
set -euo pipefail
cd "$(dirname "$0")/../.."
core="$(git rev-parse --show-toplevel)"
api="$(realpath "${1:-$core/../execkernel-api-public-prep}")"
python3 infrastructure/scripts/release_metadata.py check-env "$api"
set -a
source .artifacts/release.env
set +a
export SHOWCASE_BIND=127.0.0.1 SHOWCASE_SECURE_COOKIES=0
export SHOWCASE_PORT="${SHOWCASE_TEST_PORT:-14330}"
export COMPOSE_PARALLEL_LIMIT="${COMPOSE_PARALLEL_LIMIT:-2}"
project="execkernel-showcase-booking-ttl-$(id -u)-$$"
override="$(mktemp)"
printf '%s\n' 'services:' '  execkernel-api:' '    environment:' '      EXECKERNEL_SESSION_TTL_SECONDS: "10"' > "$override"
dc=(docker compose --env-file .artifacts/release.env -p "$project" -f compose.yaml -f compose.build.yaml -f "$override")
cleanup() {
  local rc=$?
  trap - EXIT
  if [ "$rc" -ne 0 ]; then "${dc[@]}" ps -a || true; fi
  "${dc[@]}" down -v --remove-orphans || rc=1
  rm -f "$override"
  exit "$rc"
}
trap cleanup EXIT
"${dc[@]}" build
"${dc[@]}" up -d --no-build --pull never --wait --wait-timeout 90
url="http://127.0.0.1:$SHOWCASE_PORT"
python3 infrastructure/testing/topology-check.py "$project" "$url"
"${dc[@]}" exec -T execkernel-api sh -c 'test "$EXECKERNEL_SESSION_TTL_SECONDS" = 10'
python3 infrastructure/testing/booking-ttl-check.py "$url"
echo BOOKING_ISOLATED_TTL_GATE_PASS
