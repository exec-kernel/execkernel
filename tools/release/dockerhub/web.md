![ExecKernel](https://execkernel.org/favicon.svg)

# ExecKernel Web

**The Nginx HTTP entry point for the standalone ExecKernel API.**

This image receives HTTP requests and forwards them to the matching [ExecKernel API PHP-FPM image](https://hub.docker.com/r/execkernel/api). It provides the web-facing side of the standalone two-service deployment, including the HTTP health endpoint and ingress configuration.

It is not the Showcase gateway, a web editor or an independently running workflow engine.

## Use it with the API

Release: `{{API_VERSION}}` · Platform: `linux/amd64`.

Use the [consumer Compose file](https://docs.execkernel.org/examples/getting-started/compose.yaml) and follow the [API image quick start](https://hub.docker.com/r/execkernel/api) to create the service token and start both published images.

```bash
docker pull execkernel/api:{{API_VERSION}}
docker pull execkernel/web:{{API_VERSION}}
```

Set `EXECKERNEL_API_IMAGE=execkernel/api:{{API_VERSION}}` and `EXECKERNEL_WEB_IMAGE=execkernel/web:{{API_VERSION}}` when running the consumer Compose file. Use `docker compose up -d --no-build --wait` after preparing the token as described in the API overview.

The `web` service listens on container port 8080. The supplied configuration publishes `http://127.0.0.1:4320` by default, while the API's FastCGI port 9000 stays on a private network. Use the same image release for both services.

From the deployment directory:

```bash
curl --fail --silent --show-error http://127.0.0.1:4320/healthz
docker compose ps
docker compose logs --tail 50 web api
```

Session data lives in the API's SQLite volume, not in this Nginx container. Do not expose PHP-FPM directly. For remote use, provide an appropriate TLS ingress and keep API credentials in a trusted backend.

## Project

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Español](https://docs.execkernel.org/es/) · [Showcase](https://showcase.execkernel.org/)

[API source and configuration](https://github.com/exec-kernel/execkernel-api/tree/v{{API_VERSION}}/deploy) · [Docker deployment](https://docs.execkernel.org/production/deploying-the-api/) · [Issues](https://github.com/exec-kernel/execkernel-api/issues)

ExecKernel API source is distributed under the [MIT license](https://github.com/exec-kernel/execkernel-api/blob/v{{API_VERSION}}/LICENSE). Nginx and other bundled components have their respective licenses; see the [third-party notices](https://github.com/exec-kernel/execkernel-api/blob/v{{API_VERSION}}/THIRD_PARTY_NOTICES.md).
