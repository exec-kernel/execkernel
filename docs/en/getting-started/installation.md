---
title: "Installation"
description: "Requirements and install commands for the PHP package and the JavaScript SDK."
---

What you need to install depends on where the engine will run. If your application is written in PHP, the Composer package is enough: there is no service to deploy.

## PHP package

You need PHP 8.2 or later in the PHP 8 series and Composer. Composer checks the package's dependencies and required PHP extensions. From your project root, run:

```bash
composer require execkernel/execkernel
vendor/bin/execkernel --help
```

This installs the engine, both PHP clients (local and remote) and a command-line tool for working with graphs. The second command checks that the tool starts correctly. If Composer reports a missing requirement, fix your PHP environment rather than bypassing the check.

## JavaScript and TypeScript SDK

The JavaScript package is a client for the HTTP API, so it needs a running service to talk to. Use a runtime with built-in `fetch`, such as Node.js 22:

```bash
npm install @execkernel/sdk
```

Type declarations are included, so TypeScript projects need no extra package.

## HTTP API

The API is a separate service. With Docker and Docker Compose you can start the published API and web images without cloning the repositories, installing Composer or building anything. Follow the [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/).

Next, define [your first graph](first-graph.md).

## Versions and licence

ExecKernel is in public development (0.x). A minor release may deliberately change the public contract; patch releases are intended to be compatible. Keep dependencies within the minor series you have tested and commit your lock files. See the [changelog](https://github.com/exec-kernel/execkernel/blob/main/CHANGELOG.md) for changes and the [MIT licence](https://github.com/exec-kernel/execkernel/blob/main/LICENSE) for licensing.
