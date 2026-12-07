# ExecKernel documentation deployment

The documentation source is **Core + API together**. Core owns the Starlight
site, navigation, Core Markdown and shared visual assets; API owns its own
Markdown and downloadable examples. Never publish output assembled from
unrelated versions of these two repositories.

## Release-pair authority

The Core release metadata at `release/versions.json` tracks three independent
versions. The **API Composer lock** pins an exact SHA of the compatible Core
commit. `ci/docs/resolve_release.py` verifies both manifests, the npm SDK lock,
the Core source/dist reference, and the two Git checkouts.

If Core changes but API has not yet been updated to reference that SHA, the
resolver returns `ready=false`, and **the deployment is skipped**, rather than
publishing mixed revisions. A malformed pin or mismatched package version
fails outright.

## The automated workflow

`.github/workflows/docs-workers.yml` in the Core repository:

- **Push to Core main:** reacts to docs, website, release metadata and workflow
  changes; does not deploy until the publication gate is enabled.
- **Hourly schedule:** picks up approved API-only changes without granting API
  GitHub Actions a cross-repository write credential.
- **Manual dispatch:** explicitly re-runs a compatible pair, even if a cached
  successful deployment exists.

The workflow checks out Core `main` and API `main`, reads the API Composer lock,
and **refuses mismatched SHAs**. For a compatible pair it runs the release
version verifier, installs the locked Node dependencies, generates English and
Spanish pages from both repositories, verifies generated pages and byte-exact rendered
resources (explicit release-version markers are resolved from the manifest), and stamps `_release.json` with both Git SHAs and the three package
versions.

It then uses the pinned **Cloudflare CLI `cf`** to validate the Worker as
**Static Assets only** and deploys `website/dist/docs`. No Worker JavaScript
application is required. The account ID comes from a nonsecret GitHub Actions
variable and the API token from a GitHub Actions secret; neither is written
to the site or source code.

A cache keyed by the Core/API SHA pair avoids redeploying unchanged output
on every scheduled run. It is populated **only after a successful deployment**.
A manual dispatch bypasses the cached skip for an explicit redeploy.

## Deployment safeguards

**The deployment is disabled by default.** Do not enable it until the Core
and API first commits are public, the proper domain is configured and the
publication of the web is authorized under PUB-08.E.

When authorized, the repository variable
`EXECKERNEL_DOCS_DEPLOY_ENABLED` must be set to the literal value `true`.
It is intentionally absent or `false` during D02–D06.

The release workflow explicitly builds with **`DOCS_PUBLIC=1`** and
**`DOCS_BASE_PATH=/`**. D03 made public output indexable while the default
review build still includes `noindex, nofollow` and `robots.txt: Disallow: /`.
The publication gate checks canonical URL, hreflang, Open Graph, sitemap,
robots and asset delivery **across all current English/Spanish canonical pages**, in addition
to verifying the resource inventory byte for byte after explicit version rendering. It rejects a review build.

Configure these in GitHub Actions of `exec-kernel/execkernel`:

| Kind | Key | Scope |
| --- | --- | --- |
| Secret | `CLOUDFLARE_API_TOKEN` | Cloudflare Workers Scripts Edit, account only |
| Variable | `CLOUDFLARE_ACCOUNT_ID` | Cloudflare account ID, nonsecret |
| Variable | `EXECKERNEL_DOCS_DEPLOY_ENABLED` | `false` until approved publication |

A token for **Pages** is not appropriate. No token should appear in logs,
source files, markdown, release artifacts or scripts. Keep the token restricted
to the specific Cloudflare account.

## Local validation, without deploying

From the Core root, with the API checkout in an adjacent folder:

~~~bash
python3 ci/docs/resolve_release.py \
  --core-root . --api-root ../execkernel-api-public-prep --require-ready
python3 tools/release/sync_versions.py \
  --core-root . --api-root ../execkernel-api-public-prep --check
python3 -m unittest discover -s ci/docs/tests -p 'test_*.py' -v

cd website
EXECKERNEL_API_DIR=../../execkernel-api-public-prep DOCS_BASE_PATH=/ npm ci --engine-strict
EXECKERNEL_API_DIR=../../execkernel-api-public-prep DOCS_BASE_PATH=/ npm run build
cd ..
python3 ci/docs/verify_output.py \
  --core-root . --api-root ../execkernel-api-public-prep --output website/dist/docs
cd website
./node_modules/.bin/cf deploy ./dist/docs --dry-run
~~~

The example above builds a **private review** because `DOCS_PUBLIC` is unset.
To validate a public-release build **without deploying**:

~~~bash
cd website
EXECKERNEL_API_DIR=../../execkernel-api-public-prep DOCS_BASE_PATH=/ DOCS_PUBLIC=1 npm run build
cd ..
python3 ci/docs/verify_output.py --core-root . \
  --api-root ../execkernel-api-public-prep --output website/dist/docs \
  --require-indexable
python3 ci/docs/check_site.py --output website/dist/docs \
  --navigation website/docs-navigation.json --mode production
cd website
./node_modules/.bin/cf deploy ./dist/docs --dry-run
~~~

`cf deploy ... --dry-run` makes **no Cloudflare API writes or deployment**.
Generated output, cache, and the mode-specific `public/robots.txt` are ignored
by Git. Cloudflare Static Assets reads `_redirects` and `_headers` directly:
`/` and `/es/` redirect to the appropriate overview; HTTPS `workers.dev`
previews get `X-Robots-Tag: noindex`; the custom domain remains indexable.

## Custom Domain and TLS — activation reserved for the launch

Cloudflare zone `execkernel.org` is active. **There is no deployed Worker
`execkernel-docs` and no `docs.execkernel.org` Custom Domain yet.** The
existing Universal SSL pack for `execkernel.org` and `*.execkernel.org` is
active, but live hostname routing and edge TLS cannot be verified without
an actual Worker deployment. Do **not** create an unrelated DNS A/CNAME
record for the docs subdomain: Cloudflare will create DNS and certificates
when associating a Worker Custom Domain.

After the first **authorized** production deployment under PUB-08.E:

1. Confirm Worker name **`execkernel-docs`**, source-pair manifest and the
   `EXECKERNEL_DOCS_DEPLOY_ENABLED` gate.
2. In Cloudflare → Workers & Pages → `execkernel-docs` → Settings →
   Domains & Routes → Add → **Custom Domain** → `docs.execkernel.org`.
   The API alternative is `PUT /accounts/{account_id}/workers/domains`
   with `hostname=docs.execkernel.org`, `service=execkernel-docs` and
   zone `execkernel.org`; the Worker must already exist.
3. Confirm Cloudflare created the DNS record and issued/associated TLS;
   then check live HTTPS, canonical EN/ES, redirects, sitemap, robots, cache
   headers and resources, including unknown URL 404 and `workers.dev` noindex.
4. Disable public `workers.dev` URLs if possible after binding the domain,
   or retain the noindex headers; verify that neither creates duplicate
   search-engine canonical URLs.

**D04:** configure the separate landing Worker with Workers Builds and the
authorized private GitHub repository. **E:** push **Core first, API second**,
verify hosted CI, explicitly enable the documentation deployment only when
authorized. The first Core push may precede API visibility, so the workflow
stays disabled until both are available.

Changes to the Core source (including this pipeline) change its Git SHA.
**Amend the single local Core root commit and update the exact API Composer
pin/lock before publication.** Do not import older private Git history.
