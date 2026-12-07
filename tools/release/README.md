# Release version synchronization

The source of the three **independent package versions** is
[release/versions.json](../../release/versions.json), with keys `core`, `api`
and `javascript_sdk`. Graph, schema, FlowDSL and HTTP protocol versions are
separate compatibility contracts and are never changed by this tool.

From the Core checkout, with a sibling API checkout:

~~~bash
python3 tools/release/sync_versions.py --api-root ../execkernel-api-public-prep
python3 tools/release/sync_versions.py --api-root ../execkernel-api-public-prep --check
python3 -m unittest discover -s tools/release/tests -p 'test_*.py' -v
~~~

For Core documentation alone, omit `--api-root`. When preparing a release,
**always supply the API checkout** so both README pairs are checked together.
The documentation reference matrix uses build-time version markers.

The synchronizer edits only approved source Markdown locations:

- Core README EN/ES: Core release identifier.
- API README EN/ES: independent API release identifier.

It preserves examples showing prerelease SemVer syntax and all other version
domains. It fails if the package manifests/lock disagree with the release
metadata, if a document section is missing or ambiguous, or if a version is
invalid. It validates **all** files before writing any; `--check` is read-only
and exits nonzero on stale documents. Re-running the synchronizer without
version changes is idempotent.

## Sequence before a release

1. Decide and record the versions in `release/versions.json`; update the
   actual npm SDK package and lock, and the API's exact Core dependency and
   Composer lock through the package preparation process. These are **not**
   rewritten by the documentation synchronizer.
2. Run the synchronizer for Core and API and then `--check`. Source Markdown
   is authoritative; the documentation website copies these files during its
   build. Do not edit generated website pages.
3. Before sealing commits/tags, finalize the **Core commit** and rebuild the
   API lock's `source.reference` and `dist.reference` to that exact Core
   commit. Re-run the checks and the integration tests. A Core source change
   also changes its SHA even if the package version remains the same.
4. GitHub Actions checks documentation consistency automatically: Core CI
   runs the Core-only `--check` and the self-contained Python regression tests;
   API CI fetches the exact locked Core commit, then checks both Core and API
   README versions. The Core commit must be available on GitHub
   before the API workflow can fetch that SHA. The documentation build and
   deployment remain part of PUB-08.D.

For version references in the generated documentation site and downloadable
text examples, use the manifest-backed markers described in
[website/README.md](../../website/README.md). The documentation preparation
step renders them automatically in both languages and validates generated
downloads against the same manifest. The existing source synchronization
above remains in effect only for the README pairs.

The tool neither publishes packages nor changes remote Git history.

## Showcase distribution metadata

The Showcase distribution has its own version. Supply the agreed value to
`python3 tools/release/sync_showcase.py --showcase-version "$SHOWCASE_VERSION"`,
then repeat with `--check`. The generated
`demos/shared/ui/release-versions.json` records the four distinct versions;
do not add a fourth key to the Core package version manifest. The portal uses
the Showcase value, PHP demo labels use the Core value, and the JavaScript SDK
label uses its own package value. The synchronizer also updates the API and Showcase image
defaults in the Compose files. Core CI checks the generated metadata.

The release preparation process validates the actual Core/API pin and the
dependency manifests and locks; it does not silently change them. See
[Showcase release preparation](../../demos/RELEASE.md) for the local build
and artifact checks.


## Docker Hub overviews

The five Markdown templates and short descriptions live in
`tools/release/dockerhub/`. Render them in a new directory outside the
checkout:

~~~bash
python3 tools/release/render_dockerhub.py --output /path/to/overviews
~~~

The renderer uses C/A/J/S independently and writes a manifest with the five
image tags and Markdown SHA-256 values. It does not publish. The Showcase
overview uses the prebuilt Compose file from the tagged Core checkout;
the API quick start uses the downloadable consumer Compose and graph.

After the coordinated release is published, use the manually dispatched
**Docker Hub metadata** workflow on Core main, at the exact published Core
tag. Provide the published Core version and the approved registry digest
map with keys `api`, `web`, `showcase-web`, `showcase-php`,
`showcase-node` and values `sha256:...`. The default is read-only. Only an
explicit apply runs the protected metadata job. Configure the
`dockerhub-metadata` environment with an appropriate Docker Hub identifier
variable and PAT secret, and review its access restrictions before enabling
writes. The job verifies all five tags/digests/platforms and published source
tags before authenticating. It writes only the short description and overview,
verifies public readback and retains evidence; categories, visibility and
existing tags are preserved. No credential is required for the read-only plan.
