# ExecKernel Showcase distribution

The Showcase contains twelve demos: four basics, four advanced, and four
applications. It uses four containers: an Nginx entry point, PHP-FPM for local
engine demos, Node.js for HTTP SDK demos and the webhook receiver, and the
ExecKernel API.

## Release versions

Core (including PHP SDK and CLI), API, JavaScript SDK, and Showcase distribution
have independent versions. The first three are declared in
`release/versions.json` in the Core checkout. The release coordinator supplies
the agreed Showcase version explicitly:

~~~bash
python3 tools/release/sync_showcase.py --showcase-version "$SHOWCASE_VERSION"
python3 tools/release/sync_showcase.py --showcase-version "$SHOWCASE_VERSION" --check
~~~

Run these commands from the Core root. They generate the shared frontend
release metadata and synchronize the API image defaults. They do not update
dependency manifests or lockfiles, or publish anything.

## Local release preparation

Align and regenerate the dependency manifests and lockfiles, finalize the
Core commit, and pin the API checkout to that exact commit before packaging.
Use an isolated local checkout of each repository. Build API images with
distinct local tags, not by overwriting published release tags:

~~~bash
CORE_ROOT="$PWD"
API_ROOT=/path/to/execkernel-api
(
    cd "$API_ROOT"
    EXECKERNEL_API_IMAGE=execkernel-api:showcase-local \
    EXECKERNEL_WEB_IMAGE=execkernel-web:showcase-local \
    bash deploy/build-local.sh "$CORE_ROOT"
)
SHOWCASE_API_IMAGE=execkernel-api:showcase-local \
SHOWCASE_WEB_IMAGE=execkernel-web:showcase-local \
bash demos/infrastructure/scripts/prepare-release.sh "$API_ROOT"
~~~

The preparation script generates the Core ZIP and SDK TGZ with their respective
versions under `demos/.artifacts/` (ignored by Git). It checks the actual
Core commit against the API dependency, verifies both packages and the
Showcase dependency references, and records the versions, exact Core SHA,
artifact SHA-256 values and image references in `release.env`. The Node
dependency locks must also match the TGZ SHA-512 integrity value. Docker builds
verify the artifact hashes.

## Disposable local integration check

~~~bash
cd "$CORE_ROOT/demos"
bash infrastructure/scripts/check-release.sh "$API_ROOT"
~~~

The gate verifies the prepared inputs again, builds and starts the four
containers on loopback only, checks the twelve demo routes, tests the installed
Core and SDK versions and the backend services, then removes only its disposable
containers and volumes.

To include browser E2E tests for the demos:

~~~bash
SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh "$API_ROOT"
~~~

These commands build and test locally. Publication of packages, tags, and
images, and production deployment, are separate operations.
