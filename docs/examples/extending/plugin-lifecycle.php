<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/ActivitySummaryListener.php';
require __DIR__ . '/ActivitySummaryPlugin.php';

use App\Extensions\ActivitySummaryListener;
use App\Extensions\ActivitySummaryPlugin;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$graph = (new JsonGraphLoader())->load(
    $argv[1] ?? __DIR__ . '/learning-path.json',
);
$comparison = [];

foreach ([false, true] as $enabled) {
    $activity = new ActivitySummaryListener('learning-path');
    $registry = new PluginRegistry(
        engineVersion: '0.2.0',
        compatibilityMode: CompatibilityMode::STRICT,
    );

    if ($enabled) {
        $registry->registerPluginFromManifest(
            __DIR__ . '/activity-plugin.json',
            new ActivitySummaryPlugin($activity),
        );
    }

    $engine = (new ExecKernelFactory())->build(pluginRegistry: $registry);
    $start = $engine->start(
        $graph, 'en', sessionId: 'activity-demo', timestamp: 1796374800,
    );
    $chosen = $engine->choose(
        $graph, $start->state, 101, 'en',
        sessionId: 'activity-demo', timestamp: 1796374801,
    );

    $comparison[$enabled ? 'with_plugin' : 'without_plugin'] = [
        'current_node' => $chosen->state->currentNodeId,
        'payload_type' => $chosen->payload['type'],
        'activity' => $activity->latest('activity-demo'),
    ];
}

echo json_encode($comparison, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
