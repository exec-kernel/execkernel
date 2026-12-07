# ExecKernel documentation site

This site builds the English and Spanish documentation as a standalone static
website, using the same canonical page inventory in both languages. The canonical Markdown, figures and downloadable examples live in the
core and API repositories. The site generates its content from those sources;
edit the originals in `docs/en`, `docs/es`, `docs/assets` or `docs/examples`.

## Build locally

Use Node.js >=22.23.4 and npm. Place the core and API checkouts next to each other:

```text
execkernel/
execkernel-api/
```

From the core repository's `website` directory:

```sh
npm ci --engine-strict
npm run build
```

If the API checkout has another name or location, set `EXECKERNEL_API_DIR`
to its path, relative to `website/` or absolute. The build requires matching
documentation from both repositories and fails if a listed page is missing,
if a page is absent from the navigation, or if resources conflict.

An explicit English-only review is available during translation:

```sh
DOCS_REVIEW_EN=1 DOCS_BASE_PATH=/ EXECKERNEL_API_DIR=/path/to/execkernel-api npm run build
```

This mode is non-indexable, has no Spanish navigation or routes, and cannot
be combined with `DOCS_PUBLIC=1`. The normal build requires complete EN/ES
coverage. Do not copy obsolete translations into the canonical tree to make
a build pass.

```sh
EXECKERNEL_API_DIR=/path/to/execkernel-api npm run build
```

The build writes the documentation site to `dist/docs`. Its default base path
is `/docs`; serve that directory at `/docs/` on your static HTTP server. The
English and Spanish documentation home routes redirect to their respective
introduction pages.

For a site served at the root of its own domain, build with:

```sh
DOCS_BASE_PATH=/ npm run build
```

Then serve `dist/docs` at `/`. `npm run build:docs` runs the same documentation
build and accepts the same environment variables.

Links to the project website and Showcase use their official domains.

## Navigation and generated files

`docs-navigation.json` defines the canonical page order and owner.
`scripts/sidebar.mjs` groups the same inventory into a nested sidebar;
only Getting started is open initially, plus the active page's ancestors.
The full-width header in `src/components/Header.astro` follows the landing's
visual identity, with native Starlight search and theme controls. Its EN/ES
links navigate to the corresponding canonical chapter; the logo goes to the
landing and Showcase receives the selected language. Mobile preferences stay
in the header, so the sidebar does not duplicate them. Header styles live in
`src/styles/header.css`.
`scripts/reference-layout.mjs` and the checked per-language layout plans
render reference records directly from parsed Markdown, using the styles in
`src/styles/reference.css`. The Markdown is the only source of contract data.
Retired pages and obsolete public resources are removed, not redirected. Markdown links and images are resolved against
their canonical source files during rendering. Code examples keep their contents and public URLs, except for explicit
release-version markers that are resolved during preparation.

### Release versions in documentation

Use `{{CORE_VERSION}}`, `{{API_VERSION}}` or `{{JS_SDK_VERSION}}` in
canonical Markdown (including code fences) and textual downloadable
examples when a value means the release being documented. Both languages
and both repositories use Core's `release/versions.json`. For example,
`execkernel/api:{{API_VERSION}}` and `execkernel/web:{{API_VERSION}}`
render with the same API tag. Do not query registries or use `latest`.

Ordinary version numbers are not rewritten: graph, schema, DSL, protocol,
historical releases and deliberately chosen example values remain literal.
Uppercase double-brace markers are reserved for these substitutions; an
unknown or unfinished version marker fails the build. Binary resources
without markers remain byte-identical. Canonical files are never modified
by rendering. Run `node --test scripts/tests/*.test.mjs` to check the
renderer and production assembly.

Generated Markdown, copied resources, dependencies and build output are
ignored by Git. The preparation step clears only its generated directories,
so removed pages or resources do not survive into the next build.

## Visual identity and deployment

Visual identity lives in `src/styles/identity.css`. Starlight provides
documentation navigation, search, localization and the theme selector.
The theme preference is stored in the browser for the current origin and
can be shared with the project website when both use that origin.
Cross-subdomain preference persistence is not implemented.

By default the build is a **non-indexable review**: every page includes
`noindex, nofollow` metadata and the generated `robots.txt` disallows crawling.
A public release build uses `DOCS_PUBLIC=1` and `DOCS_BASE_PATH=/` together,
which removes the review robots metadata, enables crawling, and emits
`https://docs.execkernel.org/sitemap-index.xml` in `robots.txt`.

Starlight generates canonical URLs, English/Spanish `hreflang` alternates and
Open Graph metadata for `https://docs.execkernel.org`. Its sitemap covers the current canonical page inventory (60 pages per
language when both translations are complete). Cloudflare Workers Static Assets serves the files using
`auto-trailing-slash` HTML routing, `_redirects` sends `/` and `/es/` to the
corresponding getting-started overview, and `_headers` applies security headers
and discourages indexing of `workers.dev` URLs.

Building locally does not deploy this website. Only after the Worker has been
created by an authorized publication, attach the Cloudflare Custom Domain
`docs.execkernel.org`; Cloudflare then manages the DNS record and certificate.
See `ci/docs/README.md` for the version-locked CI deployment workflow and the
explicit disabled-by-default publication switch.
