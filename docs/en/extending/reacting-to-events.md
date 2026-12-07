---
title: "Reacting to events"
description: "Run your own code when a session moves, and send engine events to other systems."
---

Using the [delivery graph](../getting-started/first-graph.md), we will keep a small "where is this order?" summary up to date every time a delivery session moves, without touching the graph.

A **listener** is your code reacting to something the engine did. Use it to *observe*. If you want to *prevent* a transition, that is a [condition or a rule](rule-plugins.md).

## Subscribe

`onGraph()` limits the subscription to one graph. Starting a session emits `runtime.session_started`; completing a choice emits `runtime.node_visited`. Save [delivery-events.php](https://docs.execkernel.org/examples/extending/delivery-events.php) beside `vendor/`, with the delivery graph in `graphs/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$summary = [];
$record = function (array $event) use (&$summary): void {
    $summary[$event['session_id']] = $event['node'] . ' ' . $event['payload_type'];
};
$engine->onGraph('runtime.session_started', 'delivery-options', $record);
$engine->onGraph('runtime.node_visited', 'delivery-options', $record);

$store = new FilesystemSessionStore(__DIR__ . '/var/events');
$id = 'order-' . bin2hex(random_bytes(8));

$confirm = static function ($result) use ($store, $id): void {
    try {
        $saved = $store->save($id, $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('State was not confirmed.');
        }
    } catch (Throwable $failure) {
        $result->eventBatch?->discard();
        throw $failure;
    }
    $result->eventBatch?->publish();
};

$start = $engine->start(
    $graph, 'en', new Context([]), sessionId: $id, deferEvents: true,
);
$confirm($start);
echo $summary[$id], PHP_EOL;

$next = $engine->choose(
    $graph, $start->state, 10, 'en', sessionId: $id, deferEvents: true,
);
echo $summary[$id], PHP_EOL;
$confirm($next);
echo $summary[$id], PHP_EOL;
```

Run `php delivery-events.php`.

```text
1 node
1 node
2 terminal
```

The second line is the important one. With `deferEvents: true`, the success event batch is held until you publish it, so you can save first and call `discard()` if saving fails. Without it, success events can be published before `choose()` returns, whether or not you store the state. Rejected attempts and diagnostic observations are not confirmed progress. This example uses a single writer; use [conditional persistence](../guides/concurrency.md) if requests compete.

| Method | Receives |
| --- | --- |
| `on($event, $callback)` | Every occurrence on this engine |
| `onGraph()`, `onFlow()`, `onSession()` | Only that graph, numeric flow id or session |

Subscriptions add up: registering the same callback globally and for a graph calls it twice. To group several subscriptions in a class, implement `RuntimeEventListenerInterface` and pass it to `$engine->attachRuntimeListener()`.

## When a listener fails

Callbacks run synchronously. If one throws, the others still run and the calculated state is not reverted, so your summary may be stale: handle failures and record them in your own sink if delivery matters. A published batch cannot be published twice, and it lives in memory: if the process dies between saving and publishing, those events are lost.

## Send events to another system

If another component should receive a typed stream instead of callbacks, pass an **event bridge**. Implement `EventBridgeInterface::publish()`, or use the in-memory one to see what comes out. Save [delivery-bridge.php](https://docs.execkernel.org/examples/extending/delivery-bridge.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ExecKernelEventType;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$bridge = new InMemoryEventBridge();
$engine = (new ExecKernelFactory())->build(eventBridge: $bridge);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$start = $engine->start($graph, 'en', sessionId: 'order-1');
$engine->choose($graph, $start->state, 10, 'en', sessionId: 'order-1');

foreach ($bridge->events() as $event) {
    if ($event->type === ExecKernelEventType::NODE_ENTER) {
        echo $event->type->value, ' ', $event->data['node_id'], PHP_EOL;
    }
}
```

Run `php delivery-bridge.php`.

```text
node.enter 1
node.enter 2
```

Bridge event names are not the listener names, and delivery is synchronous with no retry.

## Facts from your scheduler

ExecKernel does not schedule anything: a [time condition](../guides/time-conditions.md) is only evaluated when you call the engine. If your own worker wants to announce what it did, it can publish a `SchedulerEvent` through `SchedulerDispatcher`. That notifies scheduler subscribers; it does not move any session. The [external event channels example](https://docs.execkernel.org/examples/extending/external-event-channels.php) uses the learning-path definition from [SQL-backed graphs](../guides/sql-backed-graphs.md). Place [learning-path.json](https://docs.execkernel.org/examples/guides/learning-path.json) beside the script and run `php external-event-channels.php learning-path.json`. It publishes a scheduler task event and separately shows the runtime bridge observations. One does not trigger the other.

All event names are in the [event catalogue](https://docs.execkernel.org/reference/events-catalogue/).
