---
title: "Sessions and context"
description: "Drive a session with the engine and pass new values safely."
---

In the [local PHP quick start](../getting-started/local-php-quickstart.md), the client coordinated the engine, loader and store. Here we use the same [delivery graph](../getting-started/first-graph.md) directly with the engine. Each session has a current node, context (facts supplied by your application) and history (nodes visited and edges taken). Direct engine calls take that state and return the resulting state and payload; your application must retain the result.

## Set up the engine

Save [engine.php](https://docs.execkernel.org/examples/guides/engine.php) next to `vendor/`, with the delivery graph in `graphs/`. Several later guides reuse this setup.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
```

## Drive a session

There are four operations. `start()` creates a session, `getPayload()` describes the current step without moving, `choose()` takes an edge and `resume()` rebuilds the result from a saved state.

Save [drive-session.php](https://docs.execkernel.org/examples/guides/drive-session.php) in the same directory. It starts with delivery unavailable, previews a new value, chooses home delivery and finally reconstructs the result from a state snapshot:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

// Preview with a new value: $state is not modified
$updates = new Context(['delivery_available' => true]);
$preview = $engine->getPayload($graph, $state, 'en', contextUpdates: $updates);
foreach ($preview['edges'] as $edge) {
    if ($edge['id'] === 20) {
        echo $edge['availability'], PHP_EOL;
    }
}

// Choose: pass the same values again
$state = $engine->choose($graph, $state, 20, 'en', contextUpdates: $updates)->state;

// Serialize and reconstruct the state
$snapshot = $state->toArray();
$resumed = $engine->resume($graph, SessionState::fromArray($snapshot), 'en');
echo $resumed->payload['title'], PHP_EOL;
```

```text
available
Home delivery selected
```

Run `php drive-session.php`. State objects are not modified in place, so always keep the returned state. In direct integration, nothing is saved automatically. This example only reconstructs a state in memory; it does not write a persistent session. If you store snapshots yourself, only restore them from your own server-side storage, never from data sent by a browser.

## Passing new values

The **context** is what your application knows about a session, and it often grows along the way. Values passed in `contextUpdates` are merged with the stored ones to evaluate that particular call. This is how the preview above could show delivery as available while the session stayed unchanged.

Because a preview saves nothing, you must pass the values again in `choose()`. If the choice is rejected, none of them are applied.

The merge is deliberately simple: each key you send replaces the previous value, and the other keys remain. Nested values are not merged (arrays are disabled by default), `null` is not accepted and types are preserved, so `true` and `"true"` are different things.

The same graph, state, inputs, evaluation time and rule behaviour lead to the same decision. Use an explicit time in tests involving time rules, and account for external rule inputs. Preview is not a reservation: the choice is checked again. Next, see [Integrating sessions into your application](application-integration.md).
