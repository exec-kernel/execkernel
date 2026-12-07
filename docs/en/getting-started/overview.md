---
title: "What is ExecKernel?"
description: "What the engine does, when to use it and which quick start to follow."
---

ExecKernel is a graph-based workflow engine for PHP. It is meant for processes where a user or a system moves through a series of steps, and where not every step is allowed at every moment: a support assistant, a returns flow, a booking process or a product configurator.

Instead of spreading that logic across controllers and conditionals, you describe the process once as a **graph**. Its **nodes** are the steps, its **edges** are the possible transitions, and **conditions** on those edges say when each one may be taken. Every execution of the graph is a **session**, which remembers where it is and how it got there.

![A delivery graph branches into collection and home delivery. The application supplies a choice and trusted data; the engine returns the available options and session state.](https://docs.execkernel.org/docs-assets/getting-started/execution-model-en.svg)

## What the engine does, and what stays with you

Your application supplies the facts it knows, such as whether an address can be served. The engine uses them to tell you which choices are available, rejects the ones that are not and returns the content of the new step. With the same graph, state, input, time and rule behaviour, it produces the same decision.

It does not act on your behalf. Reaching the end of a graph tells your application which outcome was selected, but creating the shipment or updating the order is still your code.

## When it is a good fit

ExecKernel pays off when a process has real branching and rules you need to enforce, especially if several clients (PHP, HTTP, JavaScript) must follow the same one. For a fixed form or a single condition, plain code is simpler. Bear in mind too that an edge cannot be taken twice in the same session, which matters if your process relies on unlimited retries.

## Where to start

Read [Your first graph](first-graph.md) after [installing](installation.md), then pick the route that matches your project. All of them use the same delivery example.

| I want to... | Quick start |
| --- | --- |
| Run graphs inside my PHP application | [Local PHP](local-php-quickstart.md) |
| Keep sessions between requests | [Persistent sessions](persistent-sessions-quickstart.md) |
| Run the engine as a service | [HTTP API](https://docs.execkernel.org/getting-started/http-api-quickstart/) |
| Call that service from PHP | [Remote PHP](remote-php-quickstart.md) |
| Call it from JavaScript or TypeScript | [JavaScript and TypeScript](javascript-typescript-quickstart.md) |

Want to see a working application before writing code? Explore the [Showcase](https://showcase.execkernel.org/).
