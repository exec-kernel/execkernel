---
title: "Crear paquetes de plugins"
description: "Agrupa tus extensiones, decláralas en un manifiesto y cárgalas de forma segura."
---

Un **plugin** agrupa una o varias extensiones para que tu aplicación pueda registrarlas juntas. Utilizando el grafo de entrega de [Tu primer grafo](../getting-started/first-graph.md), empaquetaremos un listener que recopila los nodos visitados.

## Un plugin con archivo de manifiesto

Un plugin tiene dos métodos. `register()` añade extensiones; `boot()` se ejecuta una vez después de comprobarlas. El manifiesto declara exactamente lo que añadirá `register()`.

Guarda [delivery-plugin.json](https://docs.execkernel.org/examples/extending/delivery-plugin.json) junto a `vendor/`. El manifiesto identifica el plugin y su propia versión, declara qué versión de compatibilidad del motor necesita y enumera la clase del listener:

```json
{
  "name": "delivery-activity",
  "version": "1.0.0",
  "requires": {"execkernel": "{{CORE_VERSION}}"},
  "provides": {"listeners": ["DeliveryLog"]}
}
```

Guarda [delivery-plugin.php](https://docs.execkernel.org/examples/extending/delivery-plugin.php) en el mismo proyecto, con `graphs/delivery-options.json`:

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

Ejecuta `php delivery-plugin.php`. La salida es:

```text
1 -> 2
sealed
```

## Reglas del registro

- **Tú proporcionas la versión del motor.** No se lee de Composer. En este ejemplo, tanto el registro como el cargador utilizan la versión instalada de Core como valor explícito de compatibilidad de plugins. No es el valor de compatibilidad del modelo de grafo que vimos en [Versionar grafos](../guides/versioning.md). Con `STRICT`, un manifiesto incompatible se rechaza.
- **Declara lo que registras.** Una diferencia entre `provides` y `register()` hace que falle la carga. Escribir un nombre de clase en el manifiesto no la carga; utiliza tu autoloader.
- **Proporciona las dependencias mediante factories.** Sin un factory, la clase debe poder construirse sin argumentos. El factory del listener anterior devuelve el mismo objeto gestionado por la aplicación.
- **Un fallo solo revierte el registro.** Cualquier dato que `register()` o `boot()` haya escrito en otro lugar permanece escrito.
- **El sellado es definitivo.** Una vez que un motor o un cargador ha utilizado el registro, crea uno nuevo para un conjunto diferente. Registra primero todos los plugins necesarios; el orden de las capacidades determina el orden de las extensiones instanciadas. El callback `boot()` se ejecuta durante el registro, después de comprobar la declaración de capacidades, y no debe modificar el registro.

![El registro comprueba las capacidades declaradas, inicializa el plugin y después sella el registro cuando se utilizan las extensiones.](https://docs.execkernel.org/docs-assets/extending/plugin-lifecycle-es.svg)

## Puntos de extensión

| Quieres | Método | Clave de `provides` | Guía |
| --- | --- | --- | --- |
| Una condición nueva | `addRule` | `rules` | [Reglas](rule-plugins.md) |
| Reaccionar a eventos | `addListener` | `listeners` | [Eventos](reacting-to-events.md) |
| Grafos desde tu propio origen | `addLoader` | `loaders` | [Cargar y validar](loading-and-validating.md) |
| Comprobaciones adicionales de grafos | `addValidator` | `validators` | [Cargar y validar](loading-and-validating.md) |
| Datos adicionales en payloads | `addOutputHook` | `outputs` | [Payloads y salidas](payloads-and-outputs.md) |
| Un tipo nuevo de salida terminal | `addTerminalOutputType` | `terminal_outputs` | [Payloads y salidas](payloads-and-outputs.md) |
| Tu propia entrega de webhooks | `addWebhookDispatcher` | `webhooks` | [Webhooks](webhooks.md) |

Los detalles de cada campo están en la [referencia de contratos de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).
