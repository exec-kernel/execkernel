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
**always supply the API checkout** so both README pairs and both language
versions of the reference matrix are checked together.

The synchronizer edits only approved source Markdown locations:

- Core README EN/ES: Core release identifier.
- API README EN/ES: independent API release identifier.
- Core documentation EN/ES, *Version compatibility matrix*: API release,
  exact Core package requirement and JavaScript SDK release.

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
   README and reference versions. The Core commit must be available on GitHub
   before the API workflow can fetch that SHA. The documentation build and
   deployment remain part of PUB-08.D.

For version references in the generated documentation site and downloadable
text examples, use the manifest-backed markers described in
[website/README.md](../../website/README.md). The documentation preparation
step renders them automatically in both languages and validates generated
downloads against the same manifest. The existing source synchronization
above remains in effect for the README pairs and legacy reference matrix.

The tool neither publishes packages nor changes remote Git history.
