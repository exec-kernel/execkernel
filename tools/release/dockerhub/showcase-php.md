![ExecKernel](https://execkernel.org/favicon.svg)

# ExecKernel Showcase PHP

**The shared PHP runtime for demos that embed ExecKernel directly.**

This PHP-FPM image runs the Showcase applications that integrate the engine using its local PHP SDK. It contains their backend code, graph definitions and dependencies. It demonstrates how an application can use graph execution without a separate HTTP engine service.

Ten demos use this runtime: Graph Basics, Labels and Metadata, Terminal Outputs, Context and Conditions, Custom Rules, Chart Lab, Webhook Lab, QR Pass, Returns Center and Product Configurator.

## Use it in the Showcase stack

Release: `{{SHOWCASE_VERSION}}` · Core / PHP SDK: `{{CORE_VERSION}}` · Platform: `linux/amd64`.

```bash
docker pull execkernel/showcase-php:{{SHOWCASE_VERSION}}
```

This image is not an independently accessible HTTP server. Run it as the `showcase-php` service in the [four-service Compose deployment](https://hub.docker.com/r/execkernel/showcase-web) with the matching Nginx gateway, Node.js runtime and API image. The gateway forwards requests to PHP-FPM on the internal network; port 9000 should not be published directly.

The tagged [Compose file](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/demos/compose.yaml) supplies separate state volumes for the PHP demos. The complete setup uses published images and requires no local PHP installation. See the [Showcase Web overview](https://hub.docker.com/r/execkernel/showcase-web) for the startup commands.

## What to explore

- [Basic demos](https://showcase.execkernel.org/#basic-title): navigation, labels, outputs and contextual conditions.
- [Advanced demos](https://showcase.execkernel.org/#advanced-title): custom rules, plugins, webhooks and application-specific outputs.
- [Returns Center](https://showcase.execkernel.org/returns/) and [Product Configurator](https://showcase.execkernel.org/configurator/): application data and execution state.

The applications are examples; their business data and actions are demonstrative. Integrate the [PHP package](https://packagist.org/packages/execkernel/execkernel) into your own application instead of treating this demo runtime as a generic production base image.

## Project

[Live Showcase](https://showcase.execkernel.org/) · [Local PHP Quick Start](https://docs.execkernel.org/getting-started/local-php-quickstart/) · [Demo source](https://github.com/exec-kernel/execkernel/tree/v{{CORE_VERSION}}/demos)

[Website](https://execkernel.org/) · [Docs](https://docs.execkernel.org/) · [Español](https://docs.execkernel.org/es/) · [Issues](https://github.com/exec-kernel/execkernel/issues)

[MIT license](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/LICENSE) · [Showcase dependency notices](https://github.com/exec-kernel/execkernel/blob/v{{CORE_VERSION}}/demos/infrastructure/LICENSES.md)
