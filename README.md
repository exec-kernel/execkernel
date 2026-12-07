<img src="https://execkernel.org/favicon.svg" alt="ExecKernel logo" width="64" height="64">

# ExecKernel

**A deterministic, graph-based workflow engine for PHP.**

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Interactive showcase](https://showcase.execkernel.org/) · [Español](README.es.md)

Define a process as a graph instead of spreading its steps and rules across your application's controllers. ExecKernel evaluates which transitions are available, validates the requested transition and keeps track of each execution.

Use it for guided workflows, decision trees, eligibility checks, support assistants and stateful application flows. Embed the engine in PHP, or run it as an HTTP service and call it from PHP, JavaScript or TypeScript.

## How it works

A **node** represents a step or an outcome; an **edge** represents a possible transition. Conditions on edges determine which choices are available. Each **session** tracks the current step and the path taken.

For example, an eligibility check branches according to an age supplied by your application:

```mermaid
flowchart TD
    A["Eligibility check"] -->|"age >= 18"| B["Eligible"]
    A -->|"age < 18"| C["Not eligible"]
```

Given the same graph, state, inputs, time and rule behaviour, the engine produces the same decision. Your application chooses an available edge; the engine checks the choice again before changing the state.

## Features

- **Graphs and rules:** Nodes, edges and contextual or temporal conditions define the possible paths. Localized node titles, edge labels and terminal outputs support the presentation of each step.
- **State and persistence:** Sessions, history, restoration and concurrency mechanisms maintain execution state.
- **Integration and extension:** A local PHP SDK, HTTP API, JavaScript client, plugins and webhooks integrate the engine.
- **Declarative graph definitions:** Define graphs in JSON, YAML or FlowDSL. FlowDSL is ExecKernel’s native format for describing nodes, transitions and conditions.
- **Mermaid import and export:** Import an existing diagram as a starting point or export your graph for documentation and sharing. Use rich Mermaid to preserve typed conditions.
- **Extensible rules and observability:** Use custom rules, events, logging, metrics and tracing to integrate and inspect execution. Work with versioned graphs and replay recorded execution history.

## What you can build

- **Multi-step forms:** Forms with questions, validations and steps that change based on the user’s answers.
- **Guided assistants:** Support, diagnosis or configuration journeys with different paths and outcomes.
- **Approval processes:** Requests with decisions, requirements and conditions that determine the next step.
- **Product configurators:** Options that become available or unavailable based on earlier selections.
- **Application processes:** Sign-ups, bookings or requests that need different steps depending on the case.
- **Resumable processes:** Flows that can be interrupted and continued later by restoring their state.

ExecKernel controls execution, not your application's business operations. Your code supplies trusted context, handles authentication and authorization, and manages external effects and infrastructure. It is not a visual editor, a general automation platform or a distributed execution service. An edge cannot be traversed twice within a session.

## Quick start

Requirements: PHP 8.2 or later in the PHP 8 series and Composer. No HTTP server is needed for local execution.

From a new, empty project directory, install the package and copy the bundled eligibility example into your project:

```bash
composer require execkernel/execkernel
mkdir -p examples
cp vendor/execkernel/execkernel/examples/eligibility.php examples/
cp vendor/execkernel/execkernel/examples/eligibility.json examples/
vendor/bin/execkernel validate examples/eligibility.json
```

Run it with different ages and languages:

```bash
php examples/eligibility.php 21 en
# Eligible
php examples/eligibility.php 17 es
# No elegible
```

If you are working from a checkout of this repository, run `composer install` instead of installing the package and copying the files. The example is already in `examples/`.

### What the PHP code does

The example creates a local client with an engine, a graph loader and an in-memory session store. Once the client is configured, starting a session and navigating a chosen edge looks like this:

```php
$state = $client->start('eligibility', ['age' => 21], 'en');

foreach ($state->payload->edges as $edge) {
    printf("%d: %s\n", $edge['id'], $edge['availability']);
}

$state = $client->navigate($state, 10);
echo $state->payload->outputs[0]['content'], PHP_EOL;
```

Edge 10 leads to the eligible outcome. With age 17, that edge is blocked. The application cannot bypass the rule simply by requesting the edge.

See the [complete runnable PHP example](examples/eligibility.php), the [graph definition](examples/eligibility.json) and the [local PHP quick start](https://docs.execkernel.org/getting-started/local-php-quickstart/) for setup and a step-by-step explanation.

## Choose how to integrate

| I want to... | Start here |
| --- | --- |
| Embed the engine in PHP | [Local PHP](https://docs.execkernel.org/getting-started/local-php-quickstart/) |
| Continue sessions between requests | [Persistent sessions](https://docs.execkernel.org/getting-started/persistent-sessions-quickstart/) |
| Run a standalone HTTP service | [HTTP API and Docker](https://docs.execkernel.org/getting-started/http-api-quickstart/) |
| Call the API from PHP | [Remote PHP](https://docs.execkernel.org/getting-started/remote-php-quickstart/) |
| Call the API from JavaScript or TypeScript | [JavaScript and TypeScript](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) |

The [Composer package](https://packagist.org/packages/execkernel/execkernel) includes the engine, both PHP clients and the CLI. The [HTTP API](https://github.com/exec-kernel/execkernel-api) is a separate project with SQLite-backed sessions and published [Docker images](https://hub.docker.com/r/execkernel/api). The [JavaScript SDK](https://www.npmjs.com/package/@execkernel/sdk) is available on npm.

## Explore the project

- [Define your first graph](https://docs.execkernel.org/getting-started/first-graph/) and explore [graph definitions](https://docs.execkernel.org/guides/defining-graphs/).
- See the [interactive showcase](https://showcase.execkernel.org/) for twelve runnable demos, including [Technical Support](https://showcase.execkernel.org/support/), [Returns Center](https://showcase.execkernel.org/returns/) and [Product Configurator](https://showcase.execkernel.org/configurator/).
- Browse the [engine](src/), [PHP SDK](Application/sdk/php/), [JavaScript SDK](Application/sdk/js/) and [CLI](bin/execkernel), or consult the [reference](https://docs.execkernel.org/reference/finding-your-way/).

## Status and license

Version: v0.2.0. ExecKernel is in public development (0.x). Minor releases may introduce deliberate breaking changes; patch releases are intended to be compatible. Keep dependencies within the minor series you have tested and commit your lock files.

The PHP 8.2/8.3 suites and JavaScript/TypeScript checks run in CI.

[Changelog](CHANGELOG.md) · [MIT License](LICENSE) · [Third-party notices](THIRD_PARTY_NOTICES.md) · [Issues](https://github.com/exec-kernel/execkernel/issues)
