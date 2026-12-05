<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use Symfony\Component\Yaml\Yaml;

$jsonGraph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');

$definition = Yaml::parseFile(__DIR__ . '/learning-path.yaml');
if (!is_array($definition)) {
    throw new UnexpectedValueException('The YAML document must contain a graph mapping.');
}

$importer = new SchemaImporter(strict: true);
$yamlGraph = $importer->importJson($definition);

$exporter = new GraphSchemaExporter();
if ($exporter->toPayload($jsonGraph) !== $exporter->toPayload($yamlGraph)) {
    throw new RuntimeException('The definitions describe different graphs.');
}

printf(
    "%s: %d nodes, %d edges; JSON and YAML describe the same graph.\n",
    $yamlGraph->graphCode,
    count($yamlGraph->nodesById),
    count($yamlGraph->edgesById),
);
