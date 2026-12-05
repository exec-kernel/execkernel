---
title: "Eventos y listeners de runtime"
description: "Suscribe código de tu aplicación a eventos de runtime, elige su ámbito y publica los resultados después de confirmar el guardado."
---

Un evento comunica algo que ha ocurrido durante una operación del motor: se ha iniciado una sesión, se ha evaluado una condición o se ha alcanzado otro nodo. Un **listener** es código de tu aplicación que se suscribe a uno de esos eventos y recibe sus datos cuando se publican. Puedes utilizarlo para actualizar un resumen de actividad, alimentar una vista de seguimiento o conectar otra integración.

La elección del evento importa. Una evaluación puede formar parte de un intento que finalmente falla; una notificación de resultado afirma que el motor ha completado la operación. Para mostrar el avance de una sesión, aquí escucharemos eventos de resultado y veremos cómo coordinar su publicación con el guardado que realiza tu aplicación.

## Un resumen de actividad para la aplicación

Retomamos el grafo `learning-path` de [Definiciones de grafos en JSON y YAML](https://docs.execkernel.org/es/graphs/json-yaml/): en el nodo `10`, la aplicación ofrece leer una guía mediante la arista `101` o practicar mediante la `102`. Elegir la guía lleva al terminal `20`. En este ejemplo añadiremos un resumen que muestre el nodo y el tipo de pantalla de la sesión después de iniciar o elegir.

El recorrido y sus salidas siguen definidos en el grafo. El resumen pertenece a la aplicación y se construye a partir de los eventos que recibe. La figura representa cómo podría mostrarlo una interfaz; ExecKernel entrega los datos y tu aplicación decide su presentación.

![El resumen de la aplicación pasa del nodo inicial al terminal después de elegir la guía.](../../assets/extending/cards-05/activity-summary-es.svg)

## Implementar el listener

`RuntimeEventListenerInterface` pide un método `subscribe()`. El motor le entrega su `FlowEventsDispatcher`, el componente que organiza las suscripciones y distribuye los eventos. La clase siguiente escucha el inicio de sesión y la visita que resulta de una elección, acotadas al código del grafo.

```php
<?php
declare(strict_types=1);

namespace App\Extensions;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;

final class ActivitySummaryListener implements RuntimeEventListenerInterface
{
    private array $summaries = [];

    public function __construct(private readonly string $graphCode) {}

    public function subscribe(FlowEventsDispatcher $dispatcher): void
    {
        $record = function (array $event): void {
            $sessionId = $event['session_id'] ?? null;
            if (!is_string($sessionId)) {
                return;
            }

            $this->summaries[$sessionId] = [
                'node' => $event['node'],
                'payload_type' => $event['payload_type'],
                'operation' => $event['operation_kind'],
            ];
        };

        $dispatcher->onGraph('runtime.session_started', $this->graphCode, $record);
        $dispatcher->onGraph('runtime.node_visited', $this->graphCode, $record);
    }

    public function latest(string $sessionId): ?array
    {
        return $this->summaries[$sessionId] ?? null;
    }
}
```

`onGraph()` evita que este resumen reciba los eventos de otros grafos del mismo motor. Dentro del callback, `session_id` permite mantener un resumen distinto para cada sesión. El ejemplo exige un identificador de sesión al llamar al motor; si un evento no lo tiene, el listener lo omite.

De los datos recibidos conservamos solo `node`, `payload_type` y `operation_kind`. El resumen devuelve este último como `operation`, un nombre elegido por nuestra aplicación. Al iniciar, el evento es `runtime.session_started`; al completar una elección, es `runtime.node_visited`. Sus datos permiten sustituir el resumen anterior por el actual, sin contar como avances las evaluaciones intermedias.

## Conectarlo al motor y observar el resultado

Carga el grafo y adjunta el listener antes de ejecutar las operaciones. El código de la clase debe estar disponible mediante el autoloader de tu aplicación o, como en estas descargas, mediante un `require` explícito.

```php
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/ActivitySummaryListener.php';

use App\Extensions\ActivitySummaryListener;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build();
$activity = new ActivitySummaryListener('learning-path');

$engine->attachRuntimeListener($activity);
```

Esta conexión afecta a esa instancia de `$engine`. El mismo objeto `$activity` que recibe los eventos queda disponible para que tu aplicación lea el resumen.

Ahora iniciamos la sesión y elegimos la guía. Los timestamps son entradas explícitas del ejemplo, separadas por un segundo; no implican una espera.

```php
$start = $engine->start(
    $graph, 'en', sessionId: 'activity-demo', timestamp: 1796374800,
);
$before = $activity->latest('activity-demo');

$chosen = $engine->choose(
    $graph, $start->state, 101, 'en',
    sessionId: 'activity-demo', timestamp: 1796374801,
);
$after = $activity->latest('activity-demo');
```

La [ejecución completa](../../examples/extending/events-listeners.php) produce estos datos:

```json
{
    "before": {
        "node": 10,
        "payload_type": "node",
        "operation": "start"
    },
    "after": {
        "node": 20,
        "payload_type": "terminal",
        "operation": "choose"
    },
    "current_node": 20
}
```

`$before` muestra el nodo inicial y `$after` el terminal. Tu controlador puede incluir `$after` en la respuesta que utiliza la interfaz, o tu capa de presentación puede leer `latest()` directamente. El listener conserva estos datos en memoria mientras vive el objeto; si necesitas consultarlos desde otra petición o proceso, tu aplicación debe guardarlos en su propio almacenamiento.

Dispones de [ActivitySummaryListener.php](../../examples/extending/ActivitySummaryListener.php), [events-listeners.php](../../examples/extending/events-listeners.php) y el [grafo learning-path.json](../../examples/graphs/learning-path.json). Coloca los tres archivos en la raíz de tu proyecto, junto al directorio `vendor/` de una aplicación que ya utiliza ExecKernel. El script carga `vendor/autoload.php` desde esa raíz.

## Elegir el ámbito de la suscripción

Puedes registrar un callback directamente con `$engine->on(...)` o agrupar varias suscripciones en una clase como la anterior. Los métodos de ámbito están disponibles tanto en el motor como en el dispatcher que recibe `subscribe()`.

| Método | Eventos que recibe el callback |
| --- | --- |
| `on($event, $listener)` | Ese nombre de evento en todas las operaciones de la instancia. |
| `onGraph($event, $graphCode, $listener)` | Ese evento cuando coincide el código del grafo. |
| `onFlow($event, $flowId, $listener)` | Ese evento cuando incluye el identificador numérico de flujo indicado. |
| `onSession($event, $sessionId, $listener)` | Ese evento para una sesión concreta. |

Son suscripciones acumulativas: si registras la misma acción en los ámbitos global y de grafo, puede ejecutarse dos veces para un evento que coincida con ambos. Para el resumen basta el ámbito de grafo y una clave por sesión. Para seguir una única sesión ya conocida, puede resultar más cómodo `onSession()`. Registra estas conexiones antes de comenzar la operación.

## Publicar después de guardar

Por defecto, `start()` y `choose()` publican los eventos de la operación completada antes de devolver el resultado. Esto permite el ejemplo anterior, pero **completar el cálculo no significa que tu aplicación haya guardado el estado**.

Si el resumen debe representar únicamente cambios confirmados en almacenamiento, utiliza `deferEvents: true`. El resultado incluye un `RuntimeEventBatch`: un lote de eventos pendiente de publicar. En este fragmento, `$state` es el estado de partida y `$save` es una función de tu aplicación que guarda el nuevo estado y solo termina con éxito cuando se ha confirmado el guardado.

```php
$result = $engine->choose(
    $graph, $state, 101, 'en',
    sessionId: $sessionId,
    timestamp: $timestamp,
    deferEvents: true,
);

try {
    $save($sessionId, $result->state);
} catch (\Throwable $failure) {
    $result->eventBatch->discard();
    throw $failure;
}

$result->eventBatch->publish();
```

Mientras el lote siga pendiente, el listener mantiene el resumen anterior. Tras guardar y llamar a `publish()`, recibe el resultado nuevo. Si el guardado falla, `discard()` descarta el lote y el resumen permanece igual. Esta frontera se desarrolla en [Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/).

El lote solo puede consumirse una vez: una segunda publicación devuelve `false`. Vive en memoria; si el proceso termina después de guardar y antes de publicar, no queda una entrega duradera pendiente. Cuando tu aplicación necesite recuperarse de esa situación, debe conservar también el trabajo de entrega. [Entrega de webhooks, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/) explica esa responsabilidad para las notificaciones HTTP.

## Qué ocurre cuando algo falla

Si la operación del motor falla, no se publican sus eventos de resultado. Sí pueden publicarse eventos de diagnóstico del intento. Por eso el resumen escucha `runtime.node_visited` y no una evaluación de condición.

Los callbacks se ejecutan de forma síncrona durante la publicación. Si uno lanza una excepción, el dispatcher aísla ese fallo y continúa con los demás listeners; el estado calculado no se revierte. Tu resumen podría quedar desactualizado y tu aplicación debe decidir cómo registrar o recuperar el fallo. Cuando configuras el dispatcher directamente, `onDeliveryFailure()` permite observar el canal, el evento y la clase de excepción.

Un listener sirve para reaccionar a un resultado. Si necesitas impedir una transición, expresa esa decisión mediante una condición, como se explica en [Creación de reglas propias](https://docs.execkernel.org/es/extending/custom-rules/). Para reutilizar este listener al construir varios motores, continúa con [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/). El [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) reúne los nombres y contratos completos.
