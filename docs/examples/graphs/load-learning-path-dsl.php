<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$source = file_get_contents(__DIR__ . '/learning-path.flowdsl');
if ($source === false) {
    throw new RuntimeException('Could not read the FlowDSL file.');
}

$importer = new SchemaImporter(strict: true);
$graph = $importer->importDsl($source);

printf(
    "%s: %d nodes, %d edges; root %d.\n",
    $graph->graphCode,
    count($graph->nodesById),
    count($graph->edgesById),
    $graph->rootNodeId,
);

echo (new FlowDslExporter())->export($graph);
