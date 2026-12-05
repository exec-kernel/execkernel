#!/usr/bin/env bash
# Legacy command name retained for users of the old private preparation flow.
set -euo pipefail
exec bash "$(dirname "$0")/check-release.sh" "$@"
