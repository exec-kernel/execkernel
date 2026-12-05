# ExecKernel Showcase — v0.2.0 distribution

This release contains **12 approved demos**: four basics, four advanced, and four
applications. The former private Expense Approval and Playground experiments
are intentionally **not included** in the release tree, build context, web
assets, runtime services, routes or smoke tests. Their original source and
history remain in the private development candidates, outside this release.

The Showcase uses **exactly four containers**:

- Nginx (entry point and static web assets)
- PHP-FPM (local engine demos)
- Node.js (HTTP SDK-based demos and webhook receiver)
- ExecKernel API (pinned Core, authenticated session service)

## Local release preparation

From the Core repository, with the API repository checked out in a sibling
directory:

~~~bash
bash demos/infrastructure/scripts/prepare-release.sh ../execkernel-api-public-prep
~~~

This generates the versioned Core Composer ZIP and JavaScript SDK tgz in
`demos/.artifacts/` (ignored by Git). The script checks the exact Core SHA
recorded in the API Composer lock, checks the SDK dependency lock integrity for
the approved Node apps, and writes hashes into
`demos/.artifacts/release.env`. Docker builds verify these SHA-256 values.

Build API/ingress images from the same API checkout and locked Core commit:

~~~bash
cd ../execkernel-api-public-prep
EXECKERNEL_API_IMAGE=execkernel/api:0.2.0-c07 \
EXECKERNEL_WEB_IMAGE=execkernel/web:0.2.0-c07 \
bash deploy/build-local.sh ../execkernel-public-prep
~~~

The API is a separate image, rather than a fifth Showcase service. The
Showcase's Nginx/Node/PHP Compose then reuses that API image.

## Disposable local integration check

~~~bash
cd ../execkernel-public-prep/demos
bash infrastructure/scripts/check-release.sh
~~~

The gate builds and starts the four containers on **127.0.0.1 only**, checks
networks and the twelve approved demo routes, requires the frozen routes to
return HTTP 404, verifies that their build artifacts are absent, executes
backend service tests, and removes all containers and named volumes when done.

To include browser E2E tests for the approved demos, run:

~~~bash
SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh
~~~

The deployment to `showcase.execkernel.org` is managed in **PUB-08.D**; do
not expose the Compose port publicly or deploy it to Monkey during C07.
Publication of packages, Git tags and push to the GitHub repositories remain
part of PUB-08.E.
