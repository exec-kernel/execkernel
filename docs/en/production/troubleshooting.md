---
title: "Troubleshooting"
description: "Go from a symptom to the part of your integration that can explain it."
---

Start from what you can observe, find which component owns that fact, make one correction and check the same symptom again.

| Symptom | Check first |
| --- | --- |
| The graph does not load | Run `validate` on that exact file; see [graph tools](../guides/graph-tools.md) |
| An option is blocked | Current node, the edge's conditions and the context of that session |
| The screen shows an old step | Ask the backend with `resume` and redraw from its answer |
| `Session not found.` | Id, environment, expiry, deletion, storage volume |
| `401` or `429` from the API | [Access and rate limits](https://docs.execkernel.org/production/deploying-the-api/) |
| `EK-PERF-002` with a custom rule | The configured custom-rule duration threshold; see [limits](../guides/limits.md) |
| Finished, but no webhook | Publication, listener, queue, HTTP delivery, receiver |
| Slow requests | Time engine, storage, delivery and HTTP separately |

When you report or record an incident, keep the operation and time, session id, graph code and version, current node, edge, error code and any trace or operation id. Leave credentials and personal data out.

## Why is this option blocked?

Reuse the delivery graph from [Your first graph](../getting-started/first-graph.md). In a source checkout with dependencies, `bin/ek-debug` previews one edge against a saved state without choosing it. It is not a Composer-installed binary. Save [delivery-debug-state.php](https://docs.execkernel.org/examples/production/delivery-debug-state.php) beside `vendor/` and run it to write a state file:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]), timestamp: 1700000000)->state;

file_put_contents(
    __DIR__ . '/state.json',
    json_encode($state->toArray(), JSON_THROW_ON_ERROR),
);
```

```sh
php bin/ek-debug condition --graph=graphs/delivery-options.json \
  --state=state.json --edge=20 --timestamp=1700000000
```

The answer includes `"allowed": false`, `"rule": "context_value"` and `"reason": "context_value_failed"`. Exit code 0 means the diagnosis ran, not that the edge is allowed.

Keep in mind what it cannot see: your custom rules, plugins, store and sandbox are not loaded. Pass `--timestamp` when rules depend on time. Context values are hidden unless you add `--include-context`.

If the context is correct, the block is correct: explain the requirement to the user. If it is wrong, fix where your application gets that fact. Editing the state file changes nothing in your backend.

## The session cannot be recovered

The API answers a missing session with HTTP `404`, code `EK-SESSION-001`. That can mean a mistyped ID, another environment, deletion or a session removed by the store's TTL. Explicit engine expiry is a separate HTTP 410 (`EK-TIME-002`). Check the code, session ID and environment. A healthy `/healthz` does not prove that a particular session exists.

If the response to `start` was lost and you never received an ID, the supplied API has no lookup by your application's business reference. Do not assume the start failed; reconcile using your own integration records.

## A webhook did not arrive

Follow the chain: was the deferred event batch published after saving? Is the listener attached and the subscription matching? With a queued dispatcher, did something process the queue? Did the listener's `failureObserver` report a `delivery_id`? A request that timed out may still have been received, so retry the same delivery identity only through an application-controlled delivery mechanism and a receiver that can deduplicate it. Do not choose the edge again to resend a notification.

For code-by-code lookup, see [error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/).
