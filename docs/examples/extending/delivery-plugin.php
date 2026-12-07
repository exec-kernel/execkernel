<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

final class DeliveryLog implements RuntimeEventListenerInterface
{
    public array $visited = [];

    public function subscribe(FlowEventsDispatcher $dispatcher): void
    {
        $record = function (array $event): void {
            $this->visited[] = $event['node'];
        };
        $dispatcher->onGraph('runtime.session_started', 'delivery-options', $record);
        $dispatcher->onGraph('runtime.node_visited', 'delivery-options', $record);
    }
}

final class ActivityPlugin implements PluginInterface
{
    public function __construct(private readonly DeliveryLog $log)
    {
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->addListener(DeliveryLog::class, fn (): DeliveryLog => $this->log);
    }

    public function boot(): void
    {
    }
}

$log = new DeliveryLog();
$plugins = new PluginRegistry(engineVersion: '{{CORE_VERSION}}', compatibilityMode: CompatibilityMode::STRICT);
$plugins->registerPluginFromManifest(__DIR__ . '/delivery-plugin.json', new ActivityPlugin($log));

$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$graph = (new LocalGraphLoader(
    basePath: __DIR__ . '/graphs',
    pluginRegistry: $plugins,
    engineVersion: '{{CORE_VERSION}}',
))->load('delivery-options');

$start = $engine->start($graph, 'en');
$engine->choose($graph, $start->state, 10, 'en');

echo implode(' -> ', $log->visited), PHP_EOL;
echo $plugins->isSealed() ? 'sealed' : 'open', PHP_EOL;
