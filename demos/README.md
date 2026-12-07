# ExecKernel Showcase

[Español](README.es.md)

The catalogue contains four basic demos, four advanced demos and four application demos. Each application supplies its interface and business data; ExecKernel evaluates the graph and returns the execution state used by that interface.

## Run locally

Use the published images from the matching tagged Core checkout, which provides
the Compose file and graph definitions. Requires Docker with Compose and Git.
From this directory:

```bash
docker compose pull
docker compose up -d --wait
```

No build, package artifacts, checksums or local language toolchains are needed.
To compile from sources instead, see the [release preparation instructions](RELEASE.md).

The default gateway listens on `http://127.0.0.1:4330`. Set `SHOWCASE_PORT` to use another local port. No API or individual backend port is published. Internal services remain isolated behind the gateway.

The gateway is non-indexable by default (`SHOWCASE_PUBLIC=0`). Set `SHOWCASE_PUBLIC=1` only for the public deployment at `https://showcase.execkernel.org/`; this enables the sitemap and indexing of the catalogue and twelve canonical demo routes. API and individual QR pass URLs are not indexable. The common appearance preference applies to the site header and catalogue; individual demo interfaces retain their own palettes.

| Group | Demo | Path | Engine integration |
|---|---|---|---|
| Portal | Showcase | / | Catalogue |
| Basic | Graph basics | /graph-basics/ | PHP SDK |
| Basic | Labels and metadata | /labels-metadata/ | PHP SDK |
| Basic | Terminal outputs | /terminal-outputs/ | PHP SDK |
| Basic | Context and conditions | /context-conditions/ | PHP SDK |
| Advanced | Custom rules | /custom-rules/ | PHP SDK |
| Advanced | Chart Lab | /chart-lab/ | PHP SDK |
| Advanced | Webhook Lab | /webhook-lab/ | PHP SDK |
| Advanced | QR Pass | /qr-pass/ | PHP SDK |
| Application | Technical Support | /support/ | JS SDK / HTTP |
| Application | Returns Center | /returns/ | PHP SDK |
| Application | Booking Assistant | /booking/ | JS SDK / HTTP |
| Application | Product Configurator | /configurator/ | PHP SDK |

The bundled applications and portal start together. Exactly four persistent containers are used:

- `showcase-web`: Nginx, the independently built static frontends, and a private HTTP listener for the engine.
- `showcase-php`: the shared PHP-FPM runtime for PHP applications.
- `showcase-node`: one Fastify runtime with independently compiled application plugins.
- `execkernel-api`: the versioned API PHP-FPM image, reachable only through the private listener.

The gateway generates the service credential on its first start; there is no fifth initializer container. Only the public gateway port is mapped to the host. Each application has its own code, lockfiles and persistent SQLite volume; apps sharing a runtime also share its failure and resource boundary.

To stop, use `docker compose down`; this retains state volumes. The application workspace reset is visitor-scoped; `down -v` deletes the entire Compose project's persistent data and is not a visitor reset.

## Development checks

After preparing the exact Core/API pair and verified artifacts as described in
[RELEASE.md](RELEASE.md), run the isolated SDK and four-container integration checks:

```bash
bash infrastructure/scripts/smoke.sh /path/to/api-checkout
bash infrastructure/scripts/check-release.sh /path/to/api-checkout
```

The integration check uses the explicit build overlay, starts a disposable
loopback-only project, checks the twelve routes and installed packages, runs
backend tests, and removes only its own containers and volumes. Set
`SHOWCASE_RELEASE_E2E=1` to include the browser suite.

Each frontend/backend has its own manifest and lock. Shared visitor stores hold opaque ownership mappings, not business decisions. Each application implements its flows and session recovery; the build scripts use the artifacts and revisions pinned in their manifests.

See [dependency licensing](infrastructure/LICENSES.md) and [isolated SDK tests](infrastructure/smoke/README.md).

See [shared presentation and inspector contracts](shared/README.md).

The web image serves the [included frontend licenses and notices](infrastructure/licenses/NOTICE.md) at `/licenses/`.
