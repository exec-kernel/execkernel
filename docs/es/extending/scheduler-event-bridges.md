---
title: "Integración con schedulers y bridges de eventos externos"
description: "Publica hechos de un scheduler externo y recibe eventos tipados del motor mediante un bridge independiente."
---

Una aplicación puede necesitar observar trabajos ejecutados por su scheduler y enviar sucesos de navegación a otra parte del sistema. ExecKernel ofrece dos puntos de conexión para esas necesidades, con orígenes y datos diferentes.

Un **scheduler externo** decide cuándo ejecutar un trabajo y lo ejecuta. Después, su integración puede publicar un `SchedulerEvent` para que lo reciban listeners. Un **event bridge** recibe una representación tipada de determinados eventos del motor y permite que tu aplicación la entregue a otro componente.

| Necesidad | Origen del hecho | Canal de publicación | Consumidor |
| --- | --- | --- | --- |
| Registrar que terminó un trabajo programado | El worker o scheduler de tu aplicación. | `SchedulerDispatcher` publica un `SchedulerEvent` en un `FlowEventsDispatcher`. | Callbacks suscritos al evento del scheduler. |
| Comunicar que una sesión entró en un nodo | Una operación de ExecKernel. | El dispatcher transforma el evento de runtime y llama a `EventBridgeInterface::publish()`. | El adapter que tu aplicación haya conectado como bridge. |

Compartir infraestructura de eventos no convierte estos canales en una cadena automática. Publicar `SCHED.TASK.COMPLETED` entrega ese hecho a los listeners del scheduler; no genera por sí mismo un `ExecKernelEvent` para el bridge ni ejecuta una elección.

## Publicar un hecho producido por tu scheduler

Supón que tu aplicación actualiza periódicamente su catálogo de cursos. El worker existente ejecuta el trabajo `catalog-refresh-17` y, al terminar, informa de su duración y resultado. En este ejemplo publicamos ese hecho y recogemos lo que recibe un listener.

```php
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;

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
```

El callback recibe este payload:

```json
{
  "event_type": "SCHED.TASK.COMPLETED",
  "event_id": "catalog-refresh-17-completed",
  "occurred_at": "2026-12-04T09:00:00Z",
  "scheduler_instance_id": "catalog-worker-1",
  "severity": "info",
  "context": {
    "task_id": "catalog-refresh-17",
    "duration_ms": 120,
    "result": "ok"
  },
  "event_source": "scheduler",
  "event_phase": "external",
  "canonical_event": "SCHED.TASK.COMPLETED",
  "timestamp": 1796374800
}
```

`event_id` identifica el hecho externo y `scheduler_instance_id` identifica al publicador. `occurred_at` expresa el instante de ocurrencia con zona explícita; el dispatcher añade el timestamp correspondiente. `context` contiene los datos del trabajo que proporciona el scheduler. La fase `external` y el origen `scheduler` permiten distinguirlo de los resultados calculados por el motor.

La función del callback la decide tu aplicación: actualizar un indicador del catálogo, registrar una medida o avisar a otro componente. El ejemplo conserva el evento en memoria para que puedas inspeccionarlo. No ejecuta la actualización del catálogo; el hecho se publica desde el punto de tu worker donde ese trabajo ya terminó.

### Conservar la relación con una sesión

Un trabajo del catálogo puede afectar a toda la aplicación y no necesita una sesión. Si un hecho externo pertenece a una sesión concreta, `publishTaskEvent()` admite `sessionId`; también admite `flowId` para un identificador numérico de flujo. Para eventos que incluyan `graph_code` o `session_id` en su contexto, el dispatcher utiliza esos datos para las suscripciones de grafo o sesión.

Mantén coherentes esas identidades. Si pasas un `sessionId` distinto del que contiene el evento, se rechaza la publicación. Si proporcionas además un timestamp, debe coincidir con `occurred_at`. Publica los hechos externos fuera de una operación activa del motor.

`SchedulerDispatcher` tiene métodos por familias, como `publishTaskEvent()` y `publishTemporalEvent()`, que comprueban que el tipo de evento corresponda. Para publicarlos debes utilizar este canal tipado; una llamada genérica a `dispatch('SCHED.…')` no sustituye al publicador.

## Recibir eventos de runtime mediante un bridge

El segundo caso empieza dentro del motor. Retomamos el ejemplo de [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/): el grafo `learning-path` comienza en el nodo `10` y elegir la guía por la arista `101` lleva al terminal `20`. Queremos observar las entradas en esos nodos mediante un bridge.

Usaremos `InMemoryEventBridge`, que implementa `EventBridgeInterface` y conserva los objetos recibidos. Conectarlo a la factoría permite ver el contrato de salida sin introducir un servicio de mensajería en el ejemplo.

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$bridge = new InMemoryEventBridge();
$engine = (new ExecKernelFactory())->build(eventBridge: $bridge);
$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');

$start = $engine->start(
    $graph, 'en', sessionId: 'activity-demo', timestamp: 1796374800,
);
$engine->choose(
    $graph, $start->state, 101, 'en',
    sessionId: 'activity-demo', timestamp: 1796374801,
);
```

El dispatcher transforma determinados eventos de runtime en objetos `ExecKernelEvent`. Esos objetos tienen un `type` de `ExecKernelEventType`, un array `data` y campos de correlación como `sessionId`, `graphCode`, `operationId` y `eventId`.

La transformación cambia la representación. Por ejemplo, `runtime.session_started` y `runtime.node_visited` producen eventos tipados `node.enter`; el identificador de nodo aparece como `data['node_id']`. No es una copia de todos los nombres y campos del dispatcher.

Seleccionamos las entradas de nodo recibidas:

```php
use ExecKernel\Domain\Engine\ExecKernelEventType;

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
```

El resultado, limitado a esos campos, es:

```json
[
  {
    "type": "node.enter",
    "node_id": 10,
    "graph_code": "learning-path",
    "session_id": "activity-demo",
    "phase": "result"
  },
  {
    "type": "node.enter",
    "node_id": 20,
    "graph_code": "learning-path",
    "session_id": "activity-demo",
    "phase": "result"
  }
]
```

El mismo bridge puede recibir otros tipos proyectados durante estas operaciones. El filtro anterior selecciona los que necesita nuestra vista. Para tu integración, implementa `EventBridgeInterface::publish(ExecKernelEvent $event): void` y conecta esa instancia mediante `eventBridge:`. Dentro del método decides cómo transformar y entregar los datos al consumidor de tu aplicación. `LogEventBridge` es otra implementación incluida, destinada a escribir registros.

## Decidir cuándo entregar y quién ejecuta el trabajo

Los eventos de resultado llegan al bridge cuando se publica el lote de la operación. Si tu aplicación guarda el estado, puede utilizar `deferEvents: true` y publicar después de confirmar el guardado, como explica [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/#publicar-después-de-guardar). Un bridge también puede recibir eventos de diagnóstico; comprueba el tipo y la fase que corresponden a tu integración.

La llamada al bridge es síncrona. Si su `publish()` lanza una excepción, el dispatcher aísla el fallo; el cálculo de la sesión no se revierte ni aparece automáticamente un reintento. Un adapter que deba entregar datos a otro proceso necesita conectar el transporte, la conservación del trabajo y la recuperación que requiera tu aplicación. El bridge en memoria de este ejemplo no conserva eventos después de terminar el proceso.

Del mismo modo, publicar un hecho del scheduler no inicia ni reanuda una sesión. Si un trabajo programado debe avanzar una sesión, el worker de tu aplicación tendrá que obtener su estado, realizar la llamada al motor y confirmar el nuevo resultado mediante su integración de almacenamiento. Una [condición temporal o cron](https://docs.execkernel.org/es/execution/temporal-conditions/) se evalúa cuando se consulta o ejecuta el grafo; por sí sola no programa esa llamada.

La [descarga external-event-channels.php](../../examples/extending/external-event-channels.php) contiene los dos canales completos y utiliza el [grafo learning-path.json](../../examples/graphs/learning-path.json). Coloca ambos archivos en la raíz de tu proyecto, junto al directorio `vendor/`. El script carga `vendor/autoload.php` desde esa raíz. El [catálogo de eventos de runtime y scheduler](https://docs.execkernel.org/es/reference/events-catalogue/) detalla las familias, campos y proyecciones disponibles.
