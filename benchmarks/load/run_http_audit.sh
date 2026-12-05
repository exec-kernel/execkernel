#!/bin/sh
# Run inside a disposable Docker container with --network none and /app:ro.
set -eu
test "${EXECKERNEL_BENCH_ACK:-}" = isolated
export EXECKERNEL_BENCH_DIR="$(mktemp -d /tmp/execkernel-http.XXXXXXXX)"
mkdir "$EXECKERNEL_BENCH_DIR/states"
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:18080 benchmarks/load/http_router.php > "$EXECKERNEL_BENCH_DIR/server.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; rm -rf "$EXECKERNEL_BENCH_DIR"' EXIT
i=0
until php -r 'exit(@file_get_contents("http://127.0.0.1:18080/healthz")==="{\"status\":\"ok\"}"?0:1);'; do
  i=$((i+1)); test "$i" -lt 50 || { cat "$EXECKERNEL_BENCH_DIR/server.log" >&2; exit 1; }
  sleep 0.1
done
php benchmarks/load/http_load.php "$@"
