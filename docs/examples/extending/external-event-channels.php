<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ExecKernelEventType;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;

// Channel 1: a fact supplied after work done by an external scheduler.
$received = [];
$schedulerChannel = new FlowEventsDispatcher();
$schedulerChannel->on(
    'SCHED.TASK.COMPLETED',
    function (array $event) use (&$received): void {
        $received[] = $event;
    },
);
$publisher = new SchedulerDispatcher($schedulerChannel);
$publisher->publishTaskEvent(SchedulerEvent::taskCompleted(
    eventId: 'catalog-refresh-17-completed',
    occurredAt: '2026-12-04T09:00:00Z',
    schedulerInstanceId: 'catalog-worker-1',
    taskId: 'catalog-refresh-17',
    durationMs: 120,
    result: 'ok',
));

// Channel 2: runtime events projected to the bridge installed on this engine.
$bridge = new InMemoryEventBridge();
$engine = (new ExecKernelFactory())->build(eventBridge: $bridge);
$graph = (new JsonGraphLoader())->load(
    $argv[1] ?? __DIR__ . '/learning-path.json',
);
$start = $engine->start(
    $graph, 'en', sessionId: 'activity-demo', timestamp: 1796374800,
);
$engine->choose(
    $graph, $start->state, 101, 'en',
    sessionId: 'activity-demo', timestamp: 1796374801,
);

$nodeEntries = [];
foreach ($bridge->events() as $event) {
    if ($event->type === ExecKernelEventType::NODE_ENTER) {
        $nodeEntries[] = [
            'type' => $event->type->value,
            'node_id' => $event->data['node_id'],
            'graph_code' => $event->graphCode,
            'session_id' => $event->sessionId,
            'phase' => $event->phase,
        ];
    }
}

echo json_encode([
    'scheduler' => $received,
    'runtime_node_entries' => $nodeEntries,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
