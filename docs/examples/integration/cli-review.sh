#!/bin/sh
set -eu

graph=${1:?"Usage: sh cli-review.sh graph.json output-directory"}
out=${2:?"Choose a new output directory"}
if [ -e "$out" ]; then
    echo "Output directory already exists: $out" >&2
    exit 4
fi
mkdir -p "$out"

# Keep the validation report even when validation fails.
if vendor/bin/execkernel validate "$graph" --json > "$out/validation.json"; then
    :
else
    code=$?
    echo "Validation failed; read $out/validation.json" >&2
    exit "$code"
fi

vendor/bin/execkernel lint "$graph" --json > "$out/lint.json"
vendor/bin/execkernel explain "$graph" --lang=en --json > "$out/explanation.json"
vendor/bin/execkernel graph export "$graph" --format=json --out="$out/graph.json"
vendor/bin/execkernel validate "$out/graph.json" --json > "$out/export-validation.json"
vendor/bin/execkernel graph export "$graph" --format=mermaid --lang=en --out="$out/graph.mmd"

echo "Review reports and exported graph are in $out"
