<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ExecKernelEventType;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$bridge = new InMemoryEventBridge();
$engine = (new ExecKernelFactory())->build(eventBridge: $bridge);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$start = $engine->start($graph, 'en', sessionId: 'order-1');
$engine->choose($graph, $start->state, 10, 'en', sessionId: 'order-1');

foreach ($bridge->events() as $event) {
    if ($event->type === ExecKernelEventType::NODE_ENTER) {
        echo $event->type->value, ' ', $event->data['node_id'], PHP_EOL;
    }
}
