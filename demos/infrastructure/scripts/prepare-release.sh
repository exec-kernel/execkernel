#!/usr/bin/env bash
# Prepare local, reproducible v0.2.0 distribution artifacts for the twelve approved Showcase demos.
set -euo pipefail

core="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
demo="$core/demos"
api="$(realpath "${1:-$core/../execkernel-api-public-prep}")"
artifact_dir="$demo/.artifacts"
mkdir -p "$artifact_dir"

test -f "$api/composer.lock"
test -f "$core/release/versions.json"
python3 - "$core" "$api" <<'PY'
import json,subprocess,sys
from pathlib import Path
core,api=map(Path,sys.argv[1:])
versions=json.loads((core/'release/versions.json').read_text())
assert versions=={'core':'0.2.0','api':'0.2.0','javascript_sdk':'0.2.0'}, versions
locked=next(p for p in json.loads((api/'composer.lock').read_text())['packages']
            if p['name']=='execkernel/execkernel')
sha=subprocess.check_output(['git','-C',str(core),'rev-parse','HEAD'],text=True).strip()
assert locked['version']=='0.2.0'
assert locked['source']['reference']==locked['dist']['reference']==sha, (sha,locked['source']['reference'])
sdk=json.loads((core/'Application/sdk/js/package.json').read_text())
assert sdk['version']=='0.2.0' and sdk['name']=='@execkernel/sdk'
print('Core/API locked SHA verified:',sha)
PY

docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e COMPOSER_HOME=/tmp/.composer -e COMPOSER_ROOT_VERSION=0.2.0 \
    -v "$core:/app:ro" -v "$artifact_dir:/out" -w /app \
    --entrypoint composer composer:2 archive --format=zip --dir=/out \
    --file=execkernel-0.2.0

(
    cd "$core/Application/sdk/js"
    npm pack --ignore-scripts --pack-destination "$artifact_dir" --silent >/dev/null
)

core_zip="$artifact_dir/execkernel-0.2.0.zip"
sdk_tar="$artifact_dir/execkernel-sdk-0.2.0.tgz"
test -s "$core_zip"
test -s "$sdk_tar"

python3 - "$demo" <<'PY'
from pathlib import Path
import base64,hashlib,json,sys,zipfile
demo=Path(sys.argv[1])
core=demo/'.artifacts/execkernel-0.2.0.zip'
sdk=demo/'.artifacts/execkernel-sdk-0.2.0.tgz'
expected='sha512-'+base64.b64encode(hashlib.sha512(sdk.read_bytes()).digest()).decode()
with zipfile.ZipFile(core) as z:
    names=set(z.namelist())
    assert 'LICENSE' in names and 'bin/execkernel' in names and 'Application/sdk/js/index.js' in names
    assert all(not x.startswith(('vendor/','demos/','.git/','node_modules/','release/','tools/release/')) for x in names)
for app in ('technical-support','booking-assistant','infrastructure/smoke'):
    lock=(demo/app/'backend/package-lock.json') if app!='infrastructure/smoke' else (demo/app/'package-lock.json')
    sdk_pkg=json.loads(lock.read_text())['packages']['node_modules/@execkernel/sdk']
    assert sdk_pkg['version']=='0.2.0' and sdk_pkg['integrity']==expected,(app,'SDK tarball mismatch')
print('SDK SHA-512 lock integrity verified for both approved Node apps and smoke client')
PY

core_sha="$(sha256sum "$core_zip" | awk '{print $1}')"
sdk_sha="$(sha256sum "$sdk_tar" | awk '{print $1}')"
printf 'SHOWCASE_CORE_SHA256=%s\nSHOWCASE_SDK_SHA256=%s\nSHOWCASE_API_IMAGE=%s\nSHOWCASE_WEB_IMAGE=%s\n' \
    "$core_sha" "$sdk_sha" \
    "${SHOWCASE_API_IMAGE:-execkernel/api:0.2.0-c07}" \
    "${SHOWCASE_WEB_IMAGE:-execkernel/web:0.2.0-c07}" \
    > "$artifact_dir/release.env"
chmod 600 "$artifact_dir/release.env"
echo "Prepared ExecKernel Core/SDK release artifacts with verified hashes: $core_sha, $sdk_sha"
echo "Compose environment: $artifact_dir/release.env (local, ignored by Git)"
