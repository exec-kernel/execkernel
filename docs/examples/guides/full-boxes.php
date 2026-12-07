<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;

$importer = new SchemaImporter(
    strict: true,
    allowedCustomHandlers: ['full_boxes'],
);

$graph = $importer->importJson([
    'graph_code' => 'boxes',
    'root_node_id' => 1,
    'default_lang' => 'en',
    'allowed_langs' => ['en'],
    'nodes' => [
        ['id' => 1],
        ['id' => 2, 'is_terminal' => true],
    ],
    'edges' => [['id' => 10, 'from' => 1, 'to' => 2]],
    'metadata' => [
        ['node_id' => 1, 'lang' => 'en', 'title' => 'Quantity'],
        ['node_id' => 2, 'lang' => 'en', 'title' => 'Accepted'],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'en', 'text' => 'Full boxes'],
    ],
    'conditions' => [[
        'edge_id' => 10,
        'rule' => 'custom_rule',
        'params' => [
            'handler' => 'full_boxes',
            'args' => ['box_size' => 6],
        ],
    ]],
]);

$engine = (new ExecKernelFactory())->build(
    customRules: [
        'full_boxes' => <<<'RULE'
            $quantity = $api->context->get("quantity");
            $size = $args["box_size"];
            return $quantity >= $size && $quantity % $size === 0;
            RULE,
    ],
    sandboxDriver: new FiberTimeoutDriver(),
);

foreach ([12, 10] as $quantity) {
    $session = $engine->start(
        $graph, 'en', new Context(['quantity' => $quantity]),
    );
    echo $quantity, ': ', $session->payload['edges'][0]['availability'], PHP_EOL;

    try {
        $result = $engine->choose($graph, $session->state, 10, 'en');
        echo $result->payload['title'], PHP_EOL;
    } catch (ForbiddenEdgeException $error) {
        echo $error->ekCode, ' / ', $error->reason, PHP_EOL;
    }
}
