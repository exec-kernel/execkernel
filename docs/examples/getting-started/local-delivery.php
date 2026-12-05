<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$engine = (new ExecKernelFactory())->build();
$loader = new LocalGraphLoader(basePath: __DIR__ . '/graphs');
$store = new InMemorySessionStore();
$client = new ExecKernelLocalClient(
    new ExecKernelLocalAdapter($engine, $loader, $store)
);

$state = $client->start(
    'delivery-options',
    ['delivery_available' => false],
    getenv('EXECKERNEL_LANG') ?: 'en'
);

if (!$state->payload instanceof NodePayloadDTO) {
    throw new LogicException('Expected delivery choices.');
}

$before = [
    'heading' => $state->payload->title,
    'choices' => array_map(
        static fn (array $edge): array => [
            'edgeId' => $edge['id'],
            'label' => $edge['labels'][0]['text'],
            'enabled' => $edge['enabled'],
        ],
        $state->payload->edges
    ),
];

$state = $client->navigate($state, 10);

if (!$state->payload instanceof TerminalPayloadDTO) {
    throw new LogicException('Expected a collection result.');
}

$after = [
    'heading' => $state->payload->title,
    'messages' => array_column($state->payload->outputs, 'content'),
];

echo json_encode(
    ['before' => $before, 'after' => $after],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
), PHP_EOL;
