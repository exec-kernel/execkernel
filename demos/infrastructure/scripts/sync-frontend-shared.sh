#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
case "${1:-}" in
  showcase|technical-support|returns-center|product-configurator|booking-assistant|graph-basics|labels-metadata|terminal-outputs|context-conditions|custom-rules|chart-lab|webhook-lab|qr-pass) app="$1" ;;
  *) echo 'Usage: sync-frontend-shared.sh <app-directory>' >&2; exit 2 ;;
esac
# This is a generated, ignored copy; canonical source remains demos/shared.
target="$app/frontend/shared"
if [ -L "$target" ]; then echo 'Unsafe shared directory' >&2; exit 1; fi
mkdir -p "$target"
for dir in ui contracts inspector testing; do
  if [ -L "$target/$dir" ]; then echo 'Unsafe shared directory' >&2; exit 1; fi
  rm -rf -- "$target/$dir"
  cp -a "shared/$dir" "$target/$dir"
done
