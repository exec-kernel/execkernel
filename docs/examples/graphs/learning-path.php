<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$nodes = [
    10 => new Node(id: 10),
    20 => new Node(id: 20, isTerminal: true),
    30 => new Node(id: 30, isTerminal: true),
];

$edges = [
    10 => [
        new Edge(id: 101, fromNode: 10, toNode: 20),
        new Edge(id: 102, fromNode: 10, toNode: 30),
    ],
];

$metadata = [
    10 => [
        'en' => new Metadata(
            id: 1, nodeId: 10, lang: 'en',
            title: 'How would you like to learn?',
            description: 'Choose a guide to read or an exercise to try.',
            extras: ['screen' => 'learning-choice'],
        ),
        'es' => new Metadata(
            id: 2, nodeId: 10, lang: 'es',
            title: '¿Cómo quieres aprender?',
            description: 'Elige una guía para leer o un ejercicio para practicar.',
            extras: ['screen' => 'learning-choice'],
        ),
    ],
    20 => [
        'en' => new Metadata(
            id: 3, nodeId: 20, lang: 'en',
            title: 'Guide selected', extras: ['mode' => 'guide'],
        ),
        'es' => new Metadata(
            id: 4, nodeId: 20, lang: 'es',
            title: 'Guía seleccionada', extras: ['mode' => 'guide'],
        ),
    ],
    30 => [
        'en' => new Metadata(
            id: 5, nodeId: 30, lang: 'en',
            title: 'Practice selected', extras: ['mode' => 'practice'],
        ),
        'es' => new Metadata(
            id: 6, nodeId: 30, lang: 'es',
            title: 'Práctica seleccionada', extras: ['mode' => 'practice'],
        ),
    ],
];

$labels = [
    101 => [
        'en' => new EdgeLabel(101, 'en', 'Read the guide'),
        'es' => new EdgeLabel(101, 'es', 'Leer la guía'),
    ],
    102 => [
        'en' => new EdgeLabel(102, 'en', 'Practise in the browser'),
        'es' => new EdgeLabel(102, 'es', 'Practicar en el navegador'),
    ],
];

$conditions = [
    102 => [
        new Condition(
            rule: 'context_value',
            params: [
                'key' => 'practiceEnabled',
                'operator' => '==',
                'value' => true,
            ],
        ),
    ],
];

$outputs = [
    20 => [
        new TerminalOutput(
            nodeId: 20, type: 'content', lang: 'en',
            content: 'Read the guide at your own pace.',
        ),
        new TerminalOutput(
            nodeId: 20, type: 'url', lang: 'en',
            url: 'https://example.org/learning/guide', label: 'Open the guide',
        ),
        new TerminalOutput(
            nodeId: 20, type: 'content', lang: 'es',
            content: 'Lee la guía a tu ritmo.',
        ),
        new TerminalOutput(
            nodeId: 20, type: 'url', lang: 'es',
            url: 'https://example.org/learning/guide', label: 'Abrir la guía',
        ),
    ],
    30 => [
        new TerminalOutput(
            nodeId: 30, type: 'redirect',
            url: 'https://example.org/learning/practice',
        ),
    ],
];

$graph = new Graph(
    graphCode: 'learning-path',
    nodesById: $nodes,
    rootNodeId: 10,
    edgesFrom: $edges,
    labelsByEdge: $labels,
    metadataByNode: $metadata,
    outputsByNode: $outputs,
    conditionsByEdge: $conditions,
    defaultLang: 'en',
    allowedLangs: ['en', 'es'],
);

$definition = (new GraphSchemaExporter())->toPayload($graph);
$importer = new SchemaImporter(strict: true);
$graph = $importer->importJson($definition);

$lang = $argv[1] ?? 'en';
$engine = (new ExecKernelFactory())->build();
$start = $engine->start(
    $graph,
    $lang,
    new Context(['practiceEnabled' => true]),
);

echo $start->payload['title'], PHP_EOL;
foreach ($start->payload['edges'] as $edge) {
    printf("%d: %s\n", $edge['id'], $edge['labels'][0]['text']);
}

$finish = $engine->choose($graph, $start->state, 101, $lang);
echo $finish->payload['title'], PHP_EOL;
echo $finish->payload['outputs'][0]['content'], PHP_EOL;
