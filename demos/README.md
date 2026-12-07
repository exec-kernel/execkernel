# ExecKernel Showcase

[Español](README.es.md)

The catalogue contains four basic demos, four advanced demos and four application demos. Each application supplies its interface and business data; ExecKernel evaluates the graph and returns the execution state used by that interface.

## Run locally

Requires Docker Compose, Git, Node.js 22/npm, Python 3, curl, and the verified RC2 artifacts and API checkout. From this directory:

```bash
bash infrastructure/scripts/prepare-private.sh /path/to/verified-dist /path/to/api-rc2-checkout
docker compose up --build -d --wait
```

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
- `execkernel-api`: the unchanged RC2 PHP-FPM image, reachable only through the private listener.

The gateway generates the service credential on its first start; there is no fifth initializer container. Only the public gateway port is mapped to the host. Each application has its own code, lockfiles and persistent SQLite volume; apps sharing a runtime also share its failure and resource boundary.

To stop, use `docker compose down`; this retains state volumes. The application workspace reset is visitor-scoped; `down -v` deletes the entire Compose project's persistent data and is not a visitor reset.

## Checks

```bash
bash infrastructure/scripts/smoke.sh
bash infrastructure/scripts/check-prep.sh
```

The latter runs checks in a disposable Compose project; it builds all services, starts exactly four containers together, checks private API isolation and both real SDKs, runs Playwright, verifies restart persistence of state and credentials and cross-app reset isolation, and removes only its disposable project. Optionally pass the same two preparation arguments to this script. It defaults to loopback port 14330 (override with `SHOWCASE_TEST_PORT`). It requires Playwright Chromium, installed automatically if absent.

Each frontend/backend has its own manifest and lock. Shared visitor stores hold opaque ownership mappings, not business decisions. Each application implements its flows and session recovery; the build scripts use the artifacts and revisions pinned in their manifests.

See [dependency licensing](infrastructure/LICENSES.md) and [isolated SDK tests](infrastructure/smoke/README.md).

See [shared presentation and inspector contracts](shared/README.md).

The web image serves the [included frontend licenses and notices](infrastructure/licenses/NOTICE.md) at `/licenses/`.
