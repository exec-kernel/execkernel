![ExecKernel](https://execkernel.org/favicon.svg)

# ExecKernel Showcase Web

**Explore graph execution through twelve interactive demonstrations.**

This Nginx gateway includes the Showcase catalogue and frontend assets for four basic demos, four advanced demos and four example applications. It serves the browser interface, routes requests to the PHP and Node.js runtimes, and provides a private HTTP entry point for the ExecKernel API used by the remote SDK examples.

Try the [live Showcase](https://showcase.execkernel.org/) without installing anything.

## Run the complete Showcase

Release: `{{SHOWCASE_VERSION}}` · Platform: `linux/amd64`.

The Showcase is a four-service Compose deployment. The matching Core checkout supplies the Compose topology and graph files. The Showcase distribution and API have independent release versions:

| Image | Purpose |
| --- | --- |
| [execkernel/showcase-web:{{SHOWCASE_VERSION}}](https://hub.docker.com/r/execkernel/showcase-web) | Nginx gateway and static frontends |
| [execkernel/showcase-php:{{SHOWCASE_VERSION}}](https://hub.docker.com/r/execkernel/showcase-php) | Embedded PHP-engine demos |
| [execkernel/showcase-node:{{SHOWCASE_VERSION}}](https://hub.docker.com/r/execkernel/showcase-node) | Remote SDK applications and webhook receiver |
| [execkernel/api:{{API_VERSION}}](https://hub.docker.com/r/execkernel/api) | Shared PHP-FPM API with SQLite sessions |

Requirements: Docker with Compose, Git and a shell.

```bash
git clone --depth 1 --branch v{{CORE_VERSION}} https://github.com/exec-kernel/execkernel.git
cd execkernel/demos
docker compose pull
docker compose up -d --wait
```

No package artifacts, local PHP/Node toolchains, hashes, build or extra Compose override are required.

Open **http://127.0.0.1:4330/**. Only the gateway is published to the host. It initializes the shared API credential on first startup; the other services stay on private networks. The demo state and API sessions use named volumes.

To stop without removing data:

```bash
docker compose down
```

This stack is for exploring the examples, not a production multi-tenant workflow service.

## Learn by trying

Start with graph basics, localized labels, terminal outputs or contextual rules. Then explore custom rules, Chart Lab, Webhook Lab and QR Pass. The example applications demonstrate technical support, returns, bookings and product configuration.

[Interactive Showcase](https://showcase.execkernel.org/) · [Basic demos](https://showcase.execkernel.org/#basic-title) · [Advanced demos](https://showcase.execkernel.org/#advanced-title) · [Demo source](https://github.com/exec-kernel/execkernel/tree/v{{CORE_VERSION}}/demos)

[Website](https://execkernel.org/) · [Docs](https://docs.execkernel.org/) · [Español](https://docs.execkernel.org/es/) · [Issues](https://github.com/exec-kernel/execkernel/issues)

ExecKernel source is MIT-licensed. See the [license](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/LICENSE) and the [Showcase dependency notices](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/demos/infrastructure/LICENSES.md). The web image also serves frontend license notices at `/licenses/`.
