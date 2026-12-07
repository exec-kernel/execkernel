---
title: "Loading graphs"
description: "Choose where your definitions live."
---

The engine does not care where a graph comes from: the built-in loaders produce the same `Graph` type. That means you can start with files and move to a database later without changing the code that runs sessions.

| Loader | Reads from |
| --- | --- |
| `LocalGraphLoader` | A directory (or a map of arrays), selected by graph code |
| `JsonGraphLoader` | One JSON string or file |
| `DslGraphLoader` | FlowDSL text or file |
| `ArrayGraphLoader` | A PHP array you already have |
| `SqlGraphLoader` + `SqlGraphRepository` | Database tables, through PDO |

For most applications a directory is enough. Using `graphs/delivery-options.json` from [Your first graph](../getting-started/first-graph.md), save [load-delivery.php](https://docs.execkernel.org/examples/guides/load-delivery.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

// By graph code
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
echo $graph->graphCode, PHP_EOL;

// By path, checking that it is the graph you expect
$graph = (new JsonGraphLoader())->load(
    __DIR__ . '/graphs/delivery-options.json',
    expectedIdentity: 'delivery-options',
);
echo $graph->graphCode, PHP_EOL;
```

Both calls print `delivery-options`. A path or source string locates the input; the graph code identifies the definition inside it. The optional expected identity catches an accidental mismatch. If you keep definitions in SQL, your application provides the connection, schema and records; follow [SQL-backed graphs](sql-backed-graphs.md).

Loading a graph does not restore anybody's progress. [Storing sessions](session-storage.md) describes the separate persistence contract. If a built-in loader does not fit your storage, use your own implementation of the graph loader interface.
