---
title: "Integrating sessions into your application"
description: "Use a graph in a real web form, display its choices and record a confirmed business outcome."
---

The [local PHP quickstart](../getting-started/local-php-quickstart.md) ran a delivery graph in a script. A web application must also validate form data, retain the user's session and display the result of each request.

Let's see how those pieces fit together in a complete equipment-loan wizard. A person enters a name and a duration, chooses a laptop or projector, reviews the request and submits or cancels it. A projector can be requested for up to three days; a laptop can be requested for up to fourteen.

## Try the application

Download [guided-loan.zip](https://docs.execkernel.org/examples/guides/guided-loan.zip) and extract it beside your PHP project's `vendor/` directory. If you have not installed the package yet, follow [Installation](../getting-started/installation.md).

From the project root, start PHP's development server:

```bash
php -S 127.0.0.1:8080 -t guided-loan/public
```

Open [the wizard](http://127.0.0.1:8080/?lang=en) on your own machine. PHP must be able to write to `guided-loan/var/`. The server is only for local testing; the graph and saved records remain outside its document root.

Try a five-day request. Laptop is available, but Projector is disabled. Choose Laptop, reload the review screen, then submit. Reload the result: the same reference remains.

![The equipment-loan wizard after a five-day request: Laptop is available and Projector is disabled.](https://docs.execkernel.org/docs-assets/guides/guided-loan-choices-en.png)

## Decide what belongs to the graph

![Equipment-loan graph: choose Laptop through edge 101 or Projector through edge 102 when permitted; review and either submit or cancel.](https://docs.execkernel.org/docs-assets/guides/guided-loan-flow-en.svg)

The application collects and validates the initial form before starting the graph. Node `10` presents the equipment choices. Nodes `20` and `30` review a laptop and projector request respectively; terminals `90` and `91` represent submission and cancellation.

Keep the application record separate from the engine session:

| Data | Stored by |
| --- | --- |
| Requester, request reference and business status | Your application |
| Current node, context and path | Engine session storage |
| Current request reference and form token | Browser's server-side PHP session |

You can read the complete [equipment-loan graph](https://docs.execkernel.org/examples/guides/guided-loan/graphs/equipment-loan.json) and [application service](https://docs.execkernel.org/examples/guides/guided-loan/src/LoanApplication.php).

## Start with trusted context

The example's [bootstrap](https://docs.execkernel.org/examples/guides/guided-loan/bootstrap.php) creates a local client with filesystem persistence, as in [Persistent sessions](../getting-started/persistent-sessions-quickstart.md). The application service validates the requester and converts the duration to an integer from 1 to 14.

It then starts a session with the facts needed by the graph:

```php
$state = $this->client->start('equipment-loan', [
    'days' => $days,
    'projector_allowed' => $days <= 3,
], $lang);
```

The graph tests `projector_allowed` when evaluating edge `102`. PHP calculates it; the browser is not allowed to supply it. The application stores the returned `sessionId` alongside its own request reference.

## Display a step and confirm a choice

The [web controller](https://docs.execkernel.org/examples/guides/guided-loan/public/index.php) resumes the saved session and uses its node payload to render buttons. Each button submits an **edge ID**, not a destination node. The SDK's terminal payload instead supplies the final result.

When the user chooses equipment, the application proposes the corresponding context value:

```php
$context = $current->nodeId === 10
    ? match ($edgeId) {
        101 => ['equipment' => 'laptop'],
        102 => ['equipment' => 'projector'],
        default => [],
    }
    : [];
$next = $this->client->navigate($current, $edgeId, $context);
$this->synchronize($record, $next);
```

The local client returns the accepted state after persistence. The service updates its business record from that state, not from the untrusted form. A blocked choice leaves the original position intact; a stale choice requires reloading the current session. The controller checks a form token, escapes text for HTML and retains the request reference on the server.

## Record the outcome

![The wizard shows a submitted request, its retained reference and the terminal message.](https://docs.execkernel.org/docs-assets/guides/guided-loan-result-en.png)

Terminal `90` tells the application to record the request as submitted. It does not reserve stock or send an email. Those actions remain yours.

Reloading the page resumes the same engine session. The example can reconstruct its simple JSON business record from confirmed state if a subsequent record update fails. The two stores do not form one transaction, however, and this is not an exactly-once mechanism for external effects.

## Prepare requests and snapshots

The PHP SDK also offers context and edge-choice builders. They prepare request data; they do not execute transitions. A serialized SDK state or snapshot can recreate a local view, but it does not restore or rewind the session on the backend. The same distinction applies to JavaScript snapshots.

The [PHP helper example](https://docs.execkernel.org/examples/guides/helpers-payload-snapshot.php) uses the delivery graph introduced in [Your first graph](../getting-started/first-graph.md) to compare a cached view with the current backend state. Save the script beside `vendor/` and run `php helpers-payload-snapshot.php` with that graph under `graphs/`.

Consult the [PHP SDK reference](https://docs.execkernel.org/reference/php-sdk/) and [JavaScript SDK reference](https://docs.execkernel.org/reference/javascript-sdk/) for builder and snapshot signatures.

The wizard deliberately uses one browser's PHP session, not account-based authorization or shared-worker coordination. For a service accessed by several workers or devices, continue with [Storing sessions](session-storage.md) and [Concurrent requests](concurrency.md). Remote PHP and JavaScript clients follow the same principle: keep the session identifier, display the payload and act on confirmed results.
