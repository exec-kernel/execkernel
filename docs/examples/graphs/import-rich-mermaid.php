<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

require getcwd() . '/vendor/autoload.php';

$source = $argv[1] ?? 'learning-path.rich.mmd';
$destination = $argv[2] ?? 'learning-path.recovered.json';
$diagram = file_get_contents($source);
if ($diagram === false) {
    throw new RuntimeException('Cannot read the Mermaid document.');
}

$importer = new MermaidImporter(engineVersion: '1.0.0');
$definition = $importer->import($diagram);
$graph = (new ArrayGraphLoader(
    payload: $definition,
    engineVersion: '1.0.0',
))->load('learning-path');

$json = (new GraphSchemaExporter())->export($graph, 'json');
if (file_put_contents($destination, $json . PHP_EOL) === false) {
    throw new RuntimeException('Cannot write the recovered definition.');
}
