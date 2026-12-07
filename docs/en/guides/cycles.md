---
title: "Cycles"
description: "Return to earlier steps without repeating an edge."
---

Real processes often loop back: a customer reads some help and returns to the options. ExecKernel allows returning to a **node**, but never taking the same **edge** twice in a session. This lets you offer a way back without creating an endless loop.

## Try it

This small graph lets you read help, go back and finish. Save [review-loop.json](https://docs.execkernel.org/examples/guides/review-loop.json) under `graphs/`:

```json
{
  "graph_code": "review-loop",
  "graph_id": 1002,
  "root_node_id": 1,
  "default_lang": "en",
  "allowed_langs": ["en"],
  "nodes": [{"id": 1, "is_terminal": false}, {"id": 2, "is_terminal": false}, {"id": 3, "is_terminal": true}],
  "edges": [{"id": 10, "from": 1, "to": 2}, {"id": 20, "from": 2, "to": 1}, {"id": 30, "from": 1, "to": 3}],
  "labels": [{"edge_id": 10, "lang": "en", "text": "Read help"}, {"edge_id": 20, "lang": "en", "text": "Back"}, {"edge_id": 30, "lang": "en", "text": "Finish"}],
  "metadata": [{"node_id": 1, "lang": "en", "title": "Options"}, {"node_id": 2, "lang": "en", "title": "Help"}, {"node_id": 3, "lang": "en", "title": "Done"}]
}
```

Reuse [engine.php](https://docs.execkernel.org/examples/guides/engine.php) from [Sessions and context](sessions-and-context.md), including its delivery graph prerequisite. Save [review-loop.php](https://docs.execkernel.org/examples/guides/review-loop.php) in the same project. The script uses a different graph to go to the help page and back, then tries to open help a second time:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('review-loop');
$state = $engine->start($graph, 'en', new Context([]))->state;
$state = $engine->choose($graph, $state, 10, 'en')->state;
$state = $engine->choose($graph, $state, 20, 'en')->state; // back at node 1

try {
    $engine->choose($graph, $state, 10, 'en');
} catch (CycleBreakerViolationException $e) {
    echo $e->ekCode, PHP_EOL;
}

echo $engine->choose($graph, $state, 30, 'en')->payload['title'], PHP_EOL;
```

```text
EK-SEC-CYC-001
Done
```

Run `php review-loop.php`. The second attempt uses edge `10` again, so it is rejected. The session is still valid at node `1`, where the unused edge `30` finishes the process. In the payload, your interface would already have seen edge `10` marked with `"disabled_reason": "cycle_blocked"`.

## Designing loops

If a user should be able to visit something twice, model the second visit with its own edges. Make sure every point you can return to still has a way out: validation guarantees a structural path to a terminal, but not that a particular session can still use it. Self-loops, where an edge starts and ends on the same node, are rejected outright.

The protection relies on the session history, so do not trim it. A loop with no usable exit can leave a session unable to continue; test the actual contexts and history, not just the structural graph. If you want to limit the total number of transitions as well, set `FlowSecurityPolicy::maxDepth`; there is no limit by default.
