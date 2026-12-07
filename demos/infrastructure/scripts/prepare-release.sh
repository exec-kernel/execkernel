#!/usr/bin/env bash
# Prepare versioned, verified Core and SDK artifacts from the exact locked release inputs.
set -euo pipefail

core="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
demo="$core/demos"
api="$(realpath "${1:-$core/../execkernel-api-public-prep}")"
metadata="$demo/infrastructure/scripts/release_metadata.py"
artifact_dir="$demo/.artifacts"

# Refuse mismatched versions or Core/API pins before creating any artifacts.
values="$(python3 "$metadata" preflight "$api")"
read -r core_version api_version sdk_version showcase_version core_ref <<< "$values"
echo "Verified Core/API pin: $core_ref (Core $core_version, API $api_version, SDK $sdk_version, Showcase $showcase_version)"

mkdir -p "$artifact_dir"
staging="$(mktemp -d "$artifact_dir/prepare.XXXXXXXX")"
trap 'rm -rf -- "$staging"' EXIT

docker run --rm --pull never --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e COMPOSER_HOME=/tmp/.composer -e "COMPOSER_ROOT_VERSION=$core_version" \
    -v "$core:/app:ro" -v "$staging:/out" -w /app \
    --entrypoint composer composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac \
    archive --format=zip --dir=/out --file="execkernel-$core_version"

docker run --rm --pull never --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e npm_config_cache=/tmp/npm-cache -e npm_config_userconfig=/tmp/user.npmrc \
    -v "$core/Application/sdk/js:/app:ro" -v "$staging:/out" -w /app \
    --entrypoint npm node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb \
    pack --ignore-scripts --pack-destination /out --silent

# Validate manifests, locks and real package bytes before replacing candidate outputs.
python3 "$metadata" write-env "$api" --artifacts "$staging"
mv -- "$staging/execkernel-$core_version.zip" "$staging/execkernel-sdk-$sdk_version.tgz" "$artifact_dir/"
mv -- "$staging/release.env" "$artifact_dir/release.env"
python3 "$metadata" check-env "$api"
echo "Prepared versioned Core ZIP, SDK TGZ and verified .artifacts/release.env"
