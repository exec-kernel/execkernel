![ExecKernel](https://execkernel.org/favicon.svg)

# ExecKernel API

**Run deterministic, graph-based processes over HTTP.**

ExecKernel is an open-source PHP execution engine. The API image packages the engine with its HTTP service, a graph catalogue and SQLite-backed session persistence. Your application starts an execution, requests a transition and retrieves its saved state; the engine evaluates the graph and its rules.

Use this PHP-FPM image with [`execkernel/web`](https://hub.docker.com/r/execkernel/web), the matching Nginx HTTP entry point. The API container is not a standalone HTTP server.

## Run the published images

Release: `{{API_VERSION}}` · Platform: `linux/amd64`.

You need Docker with Compose, a shell, OpenSSL and curl. No PHP, Composer, engine checkout or image build is required. Start in a new directory and use an available local port.

```bash
mkdir execkernel-demo
cd execkernel-demo
mkdir -m 755 graphs
curl -fsS https://docs.execkernel.org/examples/getting-started/compose.yaml -o compose.yaml
curl -fsS https://docs.execkernel.org/examples/getting-started/delivery-options.json -o graphs/delivery-options.json
chmod 644 graphs/delivery-options.json

export EXECKERNEL_API_IMAGE=execkernel/api:{{API_VERSION}}
export EXECKERNEL_WEB_IMAGE=execkernel/web:{{API_VERSION}}

mkdir -m 700 .secrets
(umask 077; openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token

docker compose pull
docker compose up -d --no-build --wait
curl --fail --silent --show-error http://127.0.0.1:4320/healthz
```

The token is generated locally. Its private parent directory protects it on the host; the file must be readable by the nonroot API container. The health endpoint is available without the token.

Start a session using the example delivery-options graph:

```bash
curl --fail-with-body --silent --show-error \
  http://127.0.0.1:4320/execkernel/session/start \
  -H "Authorization: Bearer $(cat .secrets/api-token)" \
  -H 'Content-Type: application/json' \
  -d '{"flow":"delivery-options","lang":"en","context":{"delivery_available":false}}'
```

Keep the returned `session_id` and use the session endpoints to request a transition or resume an execution. See the [HTTP API Quick Start](https://docs.execkernel.org/getting-started/http-api-quickstart/) for the full integration model, the [endpoint reference](https://docs.execkernel.org/reference/http-api-endpoints/) for request and response contracts, and the [JavaScript/TypeScript quick start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) for the HTTP SDK.

## Deployment and persistence

- Nginx is the only service with a host port; by default it binds to loopback.
- PHP-FPM and the SQLite store remain behind the HTTP entry point.
- The named `sessions` volume keeps the database. Use `docker compose down` to stop without deleting it.
- A compatible graph catalogue and a securely managed deployment token are required. Keep the token on the server, not in browser JavaScript or source control.

For long-lived deployments, use trusted TLS ingress for remote access, back up SQLite consistently, keep the graph catalogue compatible with saved sessions and pin the image versions or digests together. Application authorization and multi-user isolation are integration responsibilities.

## Project

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Español](https://docs.execkernel.org/es/) · [Showcase](https://showcase.execkernel.org/)

[API source](https://github.com/exec-kernel/execkernel-api) · [Core source](https://github.com/exec-kernel/execkernel) · [Docker deployment](https://docs.execkernel.org/production/deploying-the-api/) · [Issues](https://github.com/exec-kernel/execkernel-api/issues)

The ExecKernel API is MIT-licensed; see its [license](https://github.com/exec-kernel/execkernel-api/blob/v{{API_VERSION}}/LICENSE) and bundled [third-party notices](https://github.com/exec-kernel/execkernel-api/blob/v{{API_VERSION}}/THIRD_PARTY_NOTICES.md).
