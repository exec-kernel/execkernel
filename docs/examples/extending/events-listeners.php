<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/ActivitySummaryListener.php';

use App\Extensions\ActivitySummaryListener;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$graph = (new JsonGraphLoader())->load(
    $argv[1] ?? __DIR__ . '/learning-path.json',
);
$engine = (new ExecKernelFactory())->build();
$activity = new ActivitySummaryListener('learning-path');
$engine->attachRuntimeListener($activity);

$start = $engine->start(
    $graph, 'en', sessionId: 'activity-demo', timestamp: 1796374800,
);
$before = $activity->latest('activity-demo');

$chosen = $engine->choose(
    $graph, $start->state, 101, 'en',
    sessionId: 'activity-demo', timestamp: 1796374801,
);
$after = $activity->latest('activity-demo');

echo json_encode([
    'before' => $before,
    'after' => $after,
    'current_node' => $chosen->state->currentNodeId,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
