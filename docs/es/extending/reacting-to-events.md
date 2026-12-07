---
title: "Reaccionar a eventos"
description: "Ejecuta tu propio código cuando avanza una sesión y envía eventos del motor a otros sistemas."
---

Utilizando el [grafo de entrega](../getting-started/first-graph.md), mantendremos actualizado un pequeño resumen de «¿Dónde está este pedido?» cada vez que avance una sesión de entrega, sin tocar el grafo.

Un **listener** es tu código reaccionando a algo que ha hecho el motor. Utilízalo para *observar*. Si quieres *impedir* una transición, eso corresponde a una [condición o regla](rule-plugins.md).

## Suscribirse

`onGraph()` limita la suscripción a un único grafo. Iniciar una sesión emite `runtime.session_started`; completar una elección emite `runtime.node_visited`. Guarda [delivery-events.php](https://docs.execkernel.org/examples/extending/delivery-events.php) junto a `vendor/`, con el grafo de entrega en `graphs/`:

```php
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
```

Ejecuta `php delivery-events.php`.

```text
1 node
1 node
2 terminal
```

La segunda línea es la importante. Con `deferEvents: true`, el lote de eventos de éxito se retiene hasta que lo publicas, de modo que puedes guardar primero y llamar a `discard()` si el guardado falla. Sin ello, los eventos de éxito pueden publicarse antes de que `choose()` termine, tanto si almacenas el estado como si no. Los intentos rechazados y las observaciones de diagnóstico no son progreso confirmado. Este ejemplo utiliza un único escritor; utiliza [persistencia condicional](../guides/concurrency.md) si las peticiones compiten.

| Método | Recibe |
| --- | --- |
| `on($event, $callback)` | Cada ocurrencia en este motor |
| `onGraph()`, `onFlow()`, `onSession()` | Solo las correspondientes a ese grafo, identificador numérico de flujo o sesión |

Las suscripciones se acumulan: registrar el mismo callback globalmente y para un grafo hace que se invoque dos veces. Para agrupar varias suscripciones en una clase, implementa `RuntimeEventListenerInterface` y pásala a `$engine->attachRuntimeListener()`.

## Cuando falla un listener

Los callbacks se ejecutan de forma síncrona. Si uno lanza una excepción, los demás siguen ejecutándose y el estado calculado no se revierte, así que tu resumen puede quedar desactualizado: gestiona los fallos y regístralos en tu propio destino si la entrega importa. Un lote publicado no puede publicarse dos veces y reside en memoria: si el proceso termina entre guardar y publicar, esos eventos se pierden.

## Enviar eventos a otro sistema

Si otro componente debe recibir una secuencia tipada en lugar de callbacks, proporciona un **puente de eventos**. Implementa `EventBridgeInterface::publish()` o utiliza el puente en memoria para ver qué produce. Guarda [delivery-bridge.php](https://docs.execkernel.org/examples/extending/delivery-bridge.php) junto a `vendor/`:

```php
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
```

Ejecuta `php delivery-bridge.php`.

```text
node.enter 1
node.enter 2
```

Los nombres de eventos del puente no son los nombres de los listeners y la entrega es síncrona, sin reintentos.

## Hechos de tu planificador

ExecKernel no programa ninguna ejecución: una [condición temporal](../guides/time-conditions.md) solo se evalúa cuando llamas al motor. Si tu propio worker quiere anunciar lo que ha hecho, puede publicar un `SchedulerEvent` mediante `SchedulerDispatcher`. Eso notifica a los suscriptores del planificador; no mueve ninguna sesión. El [ejemplo de canales de eventos externos](https://docs.execkernel.org/examples/extending/external-event-channels.php) utiliza la definición del recorrido de aprendizaje de [Grafos almacenados en SQL](../guides/sql-backed-graphs.md). Coloca [learning-path.json](https://docs.execkernel.org/examples/guides/learning-path.json) junto al script y ejecuta `php external-event-channels.php learning-path.json`. Publica un evento de tarea del planificador y muestra por separado las observaciones del puente de ejecución. Uno no activa al otro.

Todos los nombres de eventos están en el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/).
