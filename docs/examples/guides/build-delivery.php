<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Graph\{Condition, Edge, EdgeLabel, Graph, Metadata, Node};
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$graph = new Graph(
    graphCode: 'delivery-php',
    nodesById: [
        1 => new Node(id: 1),
        2 => new Node(id: 2, isTerminal: true),
        3 => new Node(id: 3, isTerminal: true),
    ],
    rootNodeId: 1,
    edgesFrom: [
        1 => [
            new Edge(id: 10, fromNode: 1, toNode: 2),
            new Edge(id: 20, fromNode: 1, toNode: 3),
        ],
    ],
    labelsByEdge: [
        10 => ['en' => new EdgeLabel(10, 'en', 'Collect from store')],
        20 => ['en' => new EdgeLabel(20, 'en', 'Home delivery')],
    ],
    metadataByNode: [
        1 => ['en' => new Metadata(id: 1, nodeId: 1, lang: 'en', title: 'Delivery method')],
        2 => ['en' => new Metadata(id: 2, nodeId: 2, lang: 'en', title: 'Collection')],
        3 => ['en' => new Metadata(id: 3, nodeId: 3, lang: 'en', title: 'Home delivery')],
    ],
    outputsByNode: [],
    conditionsByEdge: [
        20 => [
            new Condition(rule: 'context_value', params: [
                'key' => 'delivery_available',
                'operator' => '==',
                'value' => true,
            ]),
        ],
    ],
    defaultLang: 'en',
    allowedLangs: ['en'],
);

// Check rule parameters and the complete exported definition.
$definition = (new GraphSchemaExporter())->toPayload($graph);
$graph = (new SchemaImporter(strict: true))->importJson($definition);

echo $graph->graphCode, ' built', PHP_EOL;
