#!/usr/bin/env bash
# Integration gate for the 12 approved Showcase demos. Disposable, loopback only.
set -euo pipefail
cd "$(dirname "$0")/../.."
demo="$PWD"
core="$(git -C "$demo" rev-parse --show-toplevel)"
api="$(realpath "${1:-$core/../execkernel-api-public-prep}")"
if [[ ! -s .artifacts/release.env ]]; then
  bash infrastructure/scripts/prepare-release.sh "$api"
fi

python3 infrastructure/scripts/release_metadata.py check-env "$api"
set -a
source .artifacts/release.env
set +a
export SHOWCASE_BIND=127.0.0.1
export SHOWCASE_SECURE_COOKIES=0
export SHOWCASE_PORT="${SHOWCASE_TEST_PORT:-14331}"
export COMPOSE_PARALLEL_LIMIT="${COMPOSE_PARALLEL_LIMIT:-2}"

project="execkernel-c07-gate-$(id -u)-$$"
dc=(docker compose --env-file .artifacts/release.env -p "$project" -f compose.yaml -f compose.build.yaml)
cleanup() {
  result="$?"
  trap - EXIT
  if [[ "$result" -ne 0 ]]; then
    "${dc[@]}" ps -a || true
    "${dc[@]}" logs --no-color --tail 35 || true
  fi
  "${dc[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
  exit "$result"
}
trap cleanup EXIT

# Keep the Core dependency identical to the API's locked commit.
python3 "$core/tools/release/sync_versions.py" --core-root "$core" --api-root "$api" --check
python3 infrastructure/testing/runtime-versions.py
"${dc[@]}" config --quiet
if [[ "${SHOWCASE_RELEASE_SKIP_BUILD:-0}" != "1" ]]; then
  "${dc[@]}" build
fi
"${dc[@]}" up -d --no-build --pull never --wait --wait-timeout 120
url="http://127.0.0.1:$SHOWCASE_PORT"

python3 infrastructure/testing/topology-check.py "$project" "$url"
python3 - "$url" <<'PY'
import sys,urllib.request,urllib.error
base=sys.argv[1]
approved=(
  '/', '/graph-basics/','/labels-metadata/','/terminal-outputs/',
  '/context-conditions/','/custom-rules/','/chart-lab/','/webhook-lab/',
  '/qr-pass/','/returns/','/configurator/','/support/','/booking/'
)
for path in approved:
    with urllib.request.urlopen(base+path,timeout=12) as res:
        assert res.status==200,(path,res.status)
print('PUBLIC APPROVED SHOWCASE ROUTES PASS',len(approved))
for path in ('/playground/','/playground/api/healthz','/expenses/','/expenses/api/healthz'):
    try:
        urllib.request.urlopen(base+path,timeout=12)
        raise AssertionError('Frozen route reachable: '+path)
    except urllib.error.HTTPError as error:
        assert error.code==404,(path,error.code)
print('FROZEN ROUTES NOT PUBLISHED PASS')
PY
"${dc[@]}" exec -T showcase-php sh -c 'test ! -e /app/playground && test ! -e /app/expense-approval'
"${dc[@]}" exec -T showcase-node sh -c 'test ! -e /app/expense-approval'
"${dc[@]}" exec -T showcase-web sh -c 'test ! -e /usr/share/nginx/html/playground && test ! -e /usr/share/nginx/html/expenses'
echo 'Frozen demo image files excluded PASS'

# Verify installed packages against release inputs, not against their own locks.
for slug in graph-basics labels-metadata terminal-outputs context-conditions custom-rules chart-lab webhook-lab qr-pass returns-center product-configurator; do
  "${dc[@]}" exec -T -e SHOWCASE_CORE_VERSION="$SHOWCASE_CORE_VERSION" showcase-php php -r '
    require $argv[1]."/vendor/autoload.php";
    if (Composer\InstalledVersions::getPrettyVersion("execkernel/execkernel") !== getenv("SHOWCASE_CORE_VERSION")) {
        fwrite(STDERR, "Unexpected installed Core version in ".$argv[1].PHP_EOL);
        exit(1);
    }
  ' "/app/$slug"
done
for slug in technical-support booking-assistant; do
  "${dc[@]}" exec -T -e SHOWCASE_SDK_VERSION="$SHOWCASE_SDK_VERSION" showcase-node node -e '
    const root = process.argv[1];
    if (require(root + "/node_modules/@execkernel/sdk/package.json").version !== process.env.SHOWCASE_SDK_VERSION) {
      console.error("Unexpected installed SDK version in " + root);
      process.exit(1);
    }
  ' "/app/$slug"
done
echo 'INSTALLED CORE AND SDK VERSIONS PASS (10 PHP, 2 Node)'

# Real backend tests only for approved demos.
for slug in graph-basics labels-metadata terminal-outputs context-conditions custom-rules chart-lab webhook-lab qr-pass; do
  "${dc[@]}" exec -T -e SHOWCASE_CORE_VERSION="$SHOWCASE_CORE_VERSION" showcase-php php < "$slug/tests/service.php"
done
"${dc[@]}" exec -T -e RETURNS_TEST_ROOT=/app/returns-center showcase-php php < returns-center/tests/graph-design.php
"${dc[@]}" exec -T showcase-php php < returns-center/tests/case-service.php
"${dc[@]}" exec -T -e CONFIGURATOR_TEST_ROOT=/app/product-configurator showcase-php php < product-configurator/tests/graph-design.php
"${dc[@]}" exec -T showcase-php php < product-configurator/tests/case-service.php
"${dc[@]}" exec -T -e SUPPORT_FIXTURES_JSON="$(cat technical-support/fixtures/scenarios.v1.json)" showcase-node node - < technical-support/tests/graph-design.cjs
"${dc[@]}" exec -T showcase-node node - < technical-support/tests/case-service.cjs
"${dc[@]}" exec -T -e BOOKING_FIXTURES_JSON="$(cat booking-assistant/fixtures/agenda.v1.json)" showcase-node node - < booking-assistant/tests/graph-design.cjs
"${dc[@]}" exec -T showcase-node node - < booking-assistant/tests/case-service.cjs
echo 'APPROVED BACKEND SERVICE TESTS PASS'

# Browser validation deliberately excludes frozen app cases. Full E2E is C08.
if [[ "${SHOWCASE_RELEASE_E2E:-0}" == "1" ]]; then
  (
    cd infrastructure/testing
    npm ci --ignore-scripts --no-audit --no-fund
    npx playwright install chromium --only-shell
    SHOWCASE_TEST_URL="$url" npx playwright test --config playwright.release.config.ts
  )
fi
echo 'SHOWCASE_C07_FOUR_CONTAINER_GATE_PASS'
