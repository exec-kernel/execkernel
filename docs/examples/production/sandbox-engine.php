<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;

$mode = $argv[1] ?? 'fiber';
$driver = match ($mode) {
    'fiber' => new FiberTimeoutDriver(timeoutMs: 200),
    'php' => new PHPDisabledFunctionsDriver(
        timeoutMs: 200,
        memoryLimit: '16M',
        phpBinary: PHP_BINARY,
    ),
    default => throw new InvalidArgumentException('Use fiber or php.'),
};
$engine = (new ExecKernelFactory())->build(
    customRules: [
        'minimum_reviews' => 'return $api->context->get("reviewCount", 0) >= $args["minimum"];',
    ],
    sandboxDriver: $driver,
);

$graph = (new ArrayGraphLoader(
    [
        'graph_code' => 'approval-gate',
        'root_node_id' => 1,
        'default_lang' => 'en',
        'nodes' => [['id' => 1], ['id' => 2, 'is_terminal' => true]],
        'edges' => [['id' => 10, 'from' => 1, 'to' => 2]],
        'conditions' => [[
            'edge_id' => 10,
            'rule' => 'custom_rule',
            'params' => ['handler' => 'minimum_reviews', 'args' => ['minimum' => 2]],
        ]],
    ],
    allowedCustomHandlers: ['minimum_reviews'],
))->load('approval-gate');

$start = $engine->start($graph, 'en', new Context(['reviewCount' => 2]));
$before = $start->state->toArray();
try {
    $choice = $engine->choose($graph, $start->state, 10, 'en');
    $outcome = [
        'current_node' => $choice->state->currentNodeId,
        'result_type' => $choice->payload['type'],
    ];
} catch (ExecKernelException $error) {
    $outcome = [
        'error_code' => $error->ekCode,
        'exception' => (new ReflectionClass($error))->getShortName(),
        'state_changed' => $before !== $start->state->toArray(),
    ];
}

echo json_encode([
    'mode' => $mode,
    'preview' => $start->payload['edges'][0]['availability'],
] + $outcome, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
