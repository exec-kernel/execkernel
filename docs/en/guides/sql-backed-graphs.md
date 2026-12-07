---
title: "SQL-backed graphs"
description: "Store a graph definition in SQL and load it through PDO."
---

When your application manages graph definitions in a database, you can load them through `SqlGraphRepository` and `SqlGraphLoader` instead of keeping a directory of JSON files. The engine receives the same `Graph` type as in [Loading graphs](loading-graphs.md).

We will use a small learning-path graph: the reader can open a guide or practise in the browser. The practice edge is available only when `practiceEnabled` is true. This example uses a different graph from the delivery quickstart so you can also see localized text and several terminal output types.

## Prepare a database

Install the [PHP package](../getting-started/installation.md). For this example, PHP needs PDO with its SQLite driver. SQLite is the example database, not a requirement for using the core engine.

Save [learning-path.sql](https://docs.execkernel.org/examples/guides/learning-path.sql) and [load-learning-path-sqlite.php](https://docs.execkernel.org/examples/guides/load-learning-path-sqlite.php) in your project's `examples/` directory. The [equivalent JSON definition](https://docs.execkernel.org/examples/guides/learning-path.json) is also available for comparison.

The script opens a new SQLite database and applies the complete schema supplied by the package:

```php
$pdo = new PDO('sqlite:learning-graphs.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$schema = file_get_contents(
    'vendor/execkernel/execkernel/'
    . 'Infrastructure/Repository/schema/sqlite.sql'
);
$pdo->exec($schema);
```

Apply the schema once, including its empty collections such as webhook tables. Your application owns schema installation and writes; the repository reads a complete definition.

## Store the definition

The SQL download inserts the learning-path graph and all its associated records. Notice the difference between the database graph key and the IDs inside the graph:

![The learning-path definition is assembled from a graph row and child tables linked through graph_id, including nodes, edges, metadata and conditions.](https://docs.execkernel.org/docs-assets/guides/sql-definition-en.svg)

For example, the graph has database ID `1`, root node `10` and an edge `102` from node `10` to node `30`. A condition record refers to edge `102`. The `sort_order` fields preserve the order of records within their collections.

The script finishes inserting the data and commits the write transaction before loading it. You do not need to recreate the schema or reinsert the records on each application request.

## Load and use it

```php
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

$loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
$graph = $loader->load('learning-path');
```

The repository reads the records, and the loader reconstructs and validates the graph. Use that result with the engine just like any file-based definition.

From the project root, run the complete example with a **new** database filename:

```bash
php examples/load-learning-path-sqlite.php learning-graphs.sqlite en
```

Expected output:

```text
learning-path: root=10, nodes=3, edges=2
How would you like to learn?
101: Read the guide [available]
102: Practise in the browser [available]
```

The script refuses to overwrite an existing database. To experiment again, choose another filename. Change the final argument to `es` to see the Spanish presentation.

## If loading fails

Check the graph code, the complete schema, JSON values in condition fields and the consistency of node/edge references. A database may accept an edge pointing to a nonexistent node; graph validation still rejects that definition. Read the underlying validation code and context to find the bad record.

Use a PDO connection configured with exception mode. The repository needs to manage its own read transaction, so finish a caller-owned transaction first or use a separate connection for graph reads.

## MySQL

The loader and repository also support PDO MySQL. Use the package's `Infrastructure/Repository/schema/mysql.sql` instead of its SQLite schema and configure your MySQL connection. The repository uses a read-only transaction at `REPEATABLE READ` isolation to read the definition consistently.

These tables store **graph definitions**, not the progress of a user through them. Choose a separate [session store](session-storage.md) to retain sessions.
