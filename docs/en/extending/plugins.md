---
title: "Packaging plugins"
description: "Group your extensions, declare them in a manifest and load them safely."
---

A **plugin** groups one or more extensions so your application can register them together. Using the delivery graph from [Your first graph](../getting-started/first-graph.md), we will package a listener that collects visited nodes.

## A plugin with a manifest file

A plugin has two methods. `register()` adds extensions; `boot()` runs once after they have been checked. The manifest declares exactly what `register()` will add.

Save [delivery-plugin.json](https://docs.execkernel.org/examples/extending/delivery-plugin.json) beside `vendor/`. The manifest identifies the plugin and its own version, declares which engine compatibility version it needs, and lists the listener class:

```json
{
  "name": "delivery-activity",
  "version": "1.0.0",
  "requires": {"execkernel": "{{CORE_VERSION}}"},
  "provides": {"listeners": ["DeliveryLog"]}
}
```

Save [delivery-plugin.php](https://docs.execkernel.org/examples/extending/delivery-plugin.php) in the same project, with `graphs/delivery-options.json`:

```php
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
```

Run `php delivery-plugin.php`. The output is:

```text
1 -> 2
sealed
```

## Rules of the registry

- **You supply the engine version.** It is not read from Composer. In this example both the registry and loader use the installed Core release as an explicit plugin compatibility value. That is not the graph model compatibility value discussed in [Versioning graphs](../guides/versioning.md). With `STRICT`, an incompatible manifest is rejected.
- **Declare what you register.** A difference between `provides` and `register()` makes loading fail. Writing a class name in the manifest does not load it; use your autoloader.
- **Provide dependencies through factories.** Without a factory, the class must be constructible with no arguments. The listener factory above returns the same application-owned object.
- **Failure rolls back the registry only.** Anything `register()` or `boot()` already wrote elsewhere stays written.
- **Sealing is final.** Once an engine or loader has consumed the registry, create a new one for a different set. Register every required plugin first; capability order determines the order of instantiated extensions. The `boot()` callback runs during registration, after the capability declaration is checked, and must not mutate the registry.

![Registration checks declared capabilities, boots the plugin, then seals the registry when the extensions are consumed.](https://docs.execkernel.org/docs-assets/extending/plugin-lifecycle-en.svg)

## Extension points

| You want | Method | `provides` key | Guide |
| --- | --- | --- | --- |
| A new condition | `addRule` | `rules` | [Rules](rule-plugins.md) |
| React to events | `addListener` | `listeners` | [Events](reacting-to-events.md) |
| Graphs from your own source | `addLoader` | `loaders` | [Loading and validating](loading-and-validating.md) |
| Extra checks on graphs | `addValidator` | `validators` | [Loading and validating](loading-and-validating.md) |
| Extra data in payloads | `addOutputHook` | `outputs` | [Payloads and outputs](payloads-and-outputs.md) |
| A new terminal output type | `addTerminalOutputType` | `terminal_outputs` | [Payloads and outputs](payloads-and-outputs.md) |
| Your own webhook delivery | `addWebhookDispatcher` | `webhooks` | [Webhooks](webhooks.md) |

Field-by-field details are in the [plugin contracts reference](https://docs.execkernel.org/reference/plugin-extension-contracts/).
