<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$summary = [];
$record = function (array $event) use (&$summary): void {
    $summary[$event['session_id']] = $event['node'] . ' ' . $event['payload_type'];
};
$engine->onGraph('runtime.session_started', 'delivery-options', $record);
$engine->onGraph('runtime.node_visited', 'delivery-options', $record);

$store = new FilesystemSessionStore(__DIR__ . '/var/events');
$id = 'order-' . bin2hex(random_bytes(8));

$confirm = static function ($result) use ($store, $id): void {
    try {
        $saved = $store->save($id, $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('State was not confirmed.');
        }
    } catch (Throwable $failure) {
        $result->eventBatch?->discard();
        throw $failure;
    }
    $result->eventBatch?->publish();
};

$start = $engine->start(
    $graph, 'en', new Context([]), sessionId: $id, deferEvents: true,
);
$confirm($start);
echo $summary[$id], PHP_EOL;

$next = $engine->choose(
    $graph, $start->state, 10, 'en', sessionId: $id, deferEvents: true,
);
echo $summary[$id], PHP_EOL;
$confirm($next);
echo $summary[$id], PHP_EOL;
