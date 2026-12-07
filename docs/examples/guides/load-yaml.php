<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Importer\SchemaImporter;
use Symfony\Component\Yaml\Yaml;

$definition = Yaml::parseFile(__DIR__ . '/graphs/delivery-options.yaml');
$graph = (new SchemaImporter(strict: true))->importJson($definition);

echo $graph->graphCode, PHP_EOL;
