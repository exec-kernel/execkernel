<?php

declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

// Run from your application root. The SQL file stays beside this PHP file.
$database = $argv[1] ?? 'learning-graphs.sqlite';
$lang = $argv[2] ?? 'en';

if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Choose en or es.');
}
if ($database !== ':memory:' && file_exists($database)) {
    throw new RuntimeException('Choose a new SQLite file; this example creates its schema.');
}

$pdo = new PDO('sqlite:' . $database);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$schemaFile = getcwd()
    . '/vendor/execkernel/execkernel/Infrastructure/Repository/schema/sqlite.sql';
$schema = file_get_contents($schemaFile);
$rows = file_get_contents(__DIR__ . '/learning-path.sql');

if ($schema === false || $rows === false) {
    throw new RuntimeException('The schema and learning-path.sql must be readable.');
}
$pdo->exec($schema);

// Finish the write transaction before the repository opens its read transaction.
$pdo->beginTransaction();
try {
    $pdo->exec($rows);
    $pdo->commit();
} catch (Throwable $exception) {
    $pdo->rollBack();
    throw $exception;
}

$repository = new SqlGraphRepository($pdo);
$loader = new SqlGraphLoader($repository);
$graph = $loader->load('learning-path');

printf(
    "%s: root=%d, nodes=%d, edges=%d\n",
    $graph->graphCode,
    $graph->rootNodeId,
    count($graph->nodesById),
    count($graph->edgesById),
);

$engine = (new ExecKernelFactory())->build();
$result = $engine->start(
    $graph,
    $lang,
    new Context(['practiceEnabled' => true]),
);

echo $result->payload['title'] . PHP_EOL;
foreach ($result->payload['edges'] as $edge) {
    printf("%d: %s [%s]\n", $edge['id'], $edge['labels'][0]['text'], $edge['availability']);
}
