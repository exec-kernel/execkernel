---
title: "Replay and state export"
description: "Inspect a session, and find out whether a past order would still be accepted by a changed graph."
---

Two different needs: a support screen that shows **where a session is**, and an investigation into **how it got there**. They use different data.

| | State export | Execution trace |
| --- | --- | --- |
| Built from | A graph and a current state | Records your application captured at each step |
| Answers | Where it is, which path, current context | Which inputs and times each step had |
| Can be replayed | Only as a fixed-clock scenario with the required path and context | Yes, with complete valid evidence |

## Export a state

Reuse the delivery graph from [Your first graph](../getting-started/first-graph.md) under `graphs/`. Save [export-delivery.php](https://docs.execkernel.org/examples/guides/export-delivery.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

$export = (new StateExporter(engineVersion: '{{CORE_VERSION}}', sessionId: 'order-1'))->export($graph, $state, 'en');

echo 'node ', $export['current']['node_id'], PHP_EOL;
echo 'edges ', implode(',', $export['current']['available_edges']), PHP_EOL;
```

Run `php export-delivery.php`. The output is:

```text
node 1
edges 10,20
```

Notice edge `20` in that list although delivery is unavailable. **In an export, `available_edges` are the outgoing edges of the node; conditions are not evaluated.** To show real options, use the engine's payload.

## Capture the choices

To see more than a single transition, we'll use an expense request: an amount is entered, reviewed and submitted if it is at most 150. The graph records choices; your application decides what business actions follow.

Save [evidence-expense-graph.json](https://docs.execkernel.org/examples/guides/evidence-expense-graph.json), [capture-expense.php](https://docs.execkernel.org/examples/guides/capture-expense.php) and [replay-expense.php](https://docs.execkernel.org/examples/guides/replay-expense.php) next to `vendor/`. The capture program executes two choices at explicit times, first with amount 180, then with a proposed amount of 120. It records the initial state, selected edges, context changes, evaluation times and condition results.

```bash
php capture-expense.php > expense-evidence.json
php replay-expense.php
```

ExecKernel does not automatically maintain a durable trace archive. The first script captures an example in memory and serializes it through `DebugReplayExporter`. In your application, record accepted operations and their inputs when the state is confirmed. Retain the graph revision that produced them, and protect any sensitive data.

## Replay against another revision

The second script reads the captured full trace and creates a separate target graph, with a lower limit of 100 and graph version `1.1.0`. It runs strict reconstruction and comparative reevaluation.

This is the comparison call from that script; `$replay` is the configured replay engine, `$trace` is the captured full trace, and the two graph objects are the historical and target definitions:

```php
$changed = $replay->replay(ReplayScenario::fromTrace(
    $trace,
    ReplayMode::REEVALUATION,
    target: $targetGraph,
    historicalGraph: $historicalGraph,
    engineVersion: '{{CORE_VERSION}}',
    allowSideEffects: false,
    allowWebhooks: false,
));
```

The version passed here identifies the configured replay runtime, not the graph's model compatibility version. The original trace carries its own recorded version.

![The recorded expense request reached node 30 with amount 120 under limit 150. The new limit 100 rejects the second choice and leaves node 20 with the previous amount 180.](https://docs.execkernel.org/docs-assets/guides/replay-divergence-en.svg)

| Comparison | Result |
| --- | --- |
| Strict, historical definition | Final node 30 |
| Reevaluation, unchanged target | Final node 30, no divergences |
| Reevaluation, limit 100 | Final node 20, `edge_blocked` |

In strict mode, replay reconstructs the recorded path without reevaluating conditions; with the historical graph, it can also verify graph consistency. This does not prove that the original record is truthful.

Reevaluation uses the recorded choices and times with deterministic built-in conditions on the target graph. It does not execute listeners or webhooks. Unsupported rule types, including `custom_rule` on a selected edge, are rejected. No divergences means agreement within the compared path, not equivalence of every possible route.

## Inspect part of a trace

`DebugReplayExporter` can produce an inspection window. That is a view for reading, not a complete trace you can replay. To focus on the second choice, pass the **full trace** to `ReplayScenario::fromTrace()` with inclusive bounds `start: 1, end: 1`. The script includes this partial comparison and reconstructs the earlier state and history.

A plain state export lacks the recorded per-step inputs and times. With a fixed time snapshot and complete path, it can support an explicit hypothetical scenario, not establish historical agreement.

See [state export and replay contracts](https://docs.execkernel.org/reference/state-export-replay/) for formats, required fields and divergence details.
