# ExecKernel

[Español](README.es.md)

**A deterministic, graph-based workflow engine for PHP.**

Define flows as graphs, control navigation with contextual and temporal rules, and maintain execution state across interactions.

ExecKernel is an embeddable execution library, not a visual editor or an automation platform. Use it to build guided processes, decision trees, eligibility checks and stateful application flows.

## A small example

The engine evaluates transitions against the session context. Your application chooses an available transition; the engine validates it and returns the next state.

```mermaid
flowchart TD
    A["Eligibility check"] -->|"age >= 18"| B["Eligible"]
    A -->|"age < 18"| C["Not eligible"]
```

## Quick start

Requirements: PHP 8.2 or later in the PHP 8 series and Composer.

Install the PHP package in your application:

```bash
composer require execkernel/execkernel
```

To run the bundled example from a checkout of this repository:

```bash
composer install
php examples/eligibility.php 21 en
# Eligible
php examples/eligibility.php 17 es
# No elegible
```

See the [graph definition](examples/eligibility.json) and [complete PHP example](examples/eligibility.php). The example uses the local PHP SDK, an in-memory session store and explicit navigation. It does not require an HTTP server.

## Capabilities

- Graph definitions in JSON, YAML and FlowDSL, with validation, import/export and repository adapters.
- Contextual and temporal rules, controlled navigation, terminal outputs and session history.
- Session persistence contracts, versioned graphs and deterministic replay with explicit execution inputs.
- Events, plugins, webhooks, logging, metrics and tracing.
- Local and remote PHP SDK, JavaScript/TypeScript HTTP SDK and a command-line toolkit.

## Components

| Component | Role |
| --- | --- |
| [Core](src/) | Graph and execution engine |
| [PHP SDK](Application/sdk/php/) | Local and remote clients |
| [JavaScript SDK](Application/sdk/js/) | HTTP client |
| [CLI](bin/execkernel) | Graph validation and developer tools |
| [ExecKernel API](https://github.com/exec-kernel/execkernel-api) | Optional HTTP service with SQLite-backed sessions |

## Documentation

Start with the [overview](docs/en/getting-started/overview.md), [installation guide](docs/en/getting-started/installation.md) and [Local PHP Quick Start](docs/en/getting-started/local-php-quickstart.md). The documentation also covers [graph definitions](docs/en/graphs/anatomy.md), [execution](docs/en/concepts/execution-lifecycle.md), [SDK integration](docs/en/integration/local-php-sdk.md) and [Showcase examples](docs/en/examples/showcase-overview.md).

## Status and license

Version: v0.2.0. The PHP 8.2/8.3 suites and JavaScript/TypeScript checks run in CI. Authentication and authorization policies, external effects and distributed operation remain application responsibilities; the engine is not a general-purpose security boundary.

[MIT License](LICENSE) · [Third-party notices](THIRD_PARTY_NOTICES.md)
