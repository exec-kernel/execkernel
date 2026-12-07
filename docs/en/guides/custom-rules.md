---
title: "Custom rules"
description: "Use your own code to decide whether an edge can be taken."
---

When context, history and time rules are not enough, an edge can call a **handler** of yours. In this example, an order may only follow the "full boxes" route if its quantity fills boxes of six exactly.

Three things have to be in place: the graph names the handler, the factory registers its source code and a **sandbox driver** executes it.

## Example: full boxes

Save [full-boxes.php](https://docs.execkernel.org/examples/guides/full-boxes.php) beside `vendor/`. This is a separate graph from the delivery example, so the handler's own arguments and context are easy to see.

The condition names a registered handler and supplies its box size:

```json
{
  "edge_id": 10,
  "rule": "custom_rule",
  "params": {
    "handler": "full_boxes",
    "args": {"box_size": 6}
  }
}
```

The complete program defines the graph, admits the handler name during strict import, and registers its PHP source with a driver. The handler requires at least one full box and returns a boolean.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;

$importer = new SchemaImporter(
    strict: true,
    allowedCustomHandlers: ['full_boxes'],
);

$graph = $importer->importJson([
    'graph_code' => 'boxes',
    'root_node_id' => 1,
    'default_lang' => 'en',
    'allowed_langs' => ['en'],
    'nodes' => [
        ['id' => 1],
        ['id' => 2, 'is_terminal' => true],
    ],
    'edges' => [['id' => 10, 'from' => 1, 'to' => 2]],
    'metadata' => [
        ['node_id' => 1, 'lang' => 'en', 'title' => 'Quantity'],
        ['node_id' => 2, 'lang' => 'en', 'title' => 'Accepted'],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'en', 'text' => 'Full boxes'],
    ],
    'conditions' => [[
        'edge_id' => 10,
        'rule' => 'custom_rule',
        'params' => [
            'handler' => 'full_boxes',
            'args' => ['box_size' => 6],
        ],
    ]],
]);

$engine = (new ExecKernelFactory())->build(
    customRules: [
        'full_boxes' => <<<'RULE'
            $quantity = $api->context->get("quantity");
            $size = $args["box_size"];
            return $quantity >= $size && $quantity % $size === 0;
            RULE,
    ],
    sandboxDriver: new FiberTimeoutDriver(),
);

foreach ([12, 10] as $quantity) {
    $session = $engine->start(
        $graph, 'en', new Context(['quantity' => $quantity]),
    );
    echo $quantity, ': ', $session->payload['edges'][0]['availability'], PHP_EOL;

    try {
        $result = $engine->choose($graph, $session->state, 10, 'en');
        echo $result->payload['title'], PHP_EOL;
    } catch (ForbiddenEdgeException $error) {
        echo $error->ekCode, ' / ', $error->reason, PHP_EOL;
    }
}
```

Run `php full-boxes.php`:

```text
12: pending
Accepted
10: pending
EK-SEC-NAV-002 / custom_rule_failed
```

The handler reads the candidate context through `$api->context->get()` and receives the graph's `args` as `$args`. Use trusted, validated input; an allowlisted handler name does not install its code. Never register source supplied by a form.

The preview does not execute this handler. Both quantities appear as `pending`; when a choice is attempted, the handler decides whether it passes. A built-in condition earlier on the edge can block the choice before the handler runs.

## Choosing a driver

The engine has no elapsed-time acceptance threshold for custom rules by default. A driver may have its own timeout, and you can additionally set `PerformanceBudget::customRuleMaxMs` when building the engine.

| Driver | Execution boundary |
| --- | --- |
| `FiberTimeoutDriver` | Same PHP process; checks elapsed time after execution. It cannot interrupt arbitrary PHP code. Use trusted code only. |
| `PHPDisabledFunctionsDriver` | Supervised PHP CLI subprocess with restricted functions, memory and filesystem settings. Allow for process startup. |
| `DockerIsolatedDriver` | Delegates execution to a supplied command or callable. Isolation depends on that implementation; the class alone does not create an isolated container. |

A timeout reported by a driver and an engine budget overrun are different failures. Increasing one threshold does not increase another. See [Limits and circuit breakers](limits.md). For a registered rule type rather than a sandboxed source handler, see [Rules as plugins](https://docs.execkernel.org/extending/rule-plugins/).

## False is not failure

| Outcome | Exception (code) |
| --- | --- |
| Handler returns `false` | `ForbiddenEdgeException` (`EK-SEC-NAV-002`) |
| Returns something that is not a boolean | `SandboxInvalidReturnException` (`EK-RULE-022`) |
| Runtime error, forbidden code or driver timeout | `SandboxRuntimeException` (`EK-RULE-021`) |
| No driver configured | `SandboxDriverUnavailableException` (`EK-FATAL-003`) |
| Over the time budget | `UserRuleTooSlowException` (`EK-PERF-002`) |

Only the first one means the user's data did not qualify. The rest are technical problems and should be reported as such. A general rule budget can also fail with `EK-RULE-004`, and the handler's circuit can open after repeated execution failures. Returning a normal boolean clears accumulated failures; it is not itself a failure.
