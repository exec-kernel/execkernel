---
title: "Métricas y analítica"
description: "Mide lo que hace el motor y comunica los pasos completados a la analítica de producto."
---

Volviendo al [grafo de entrega](../getting-started/first-graph.md), esta página responde a dos preguntas distintas. Operaciones pregunta «¿Con qué frecuencia fallan las elecciones?»; producto pregunta «¿Qué opción de entrega eligen los usuarios?». Las métricas sirven para la primera y los eventos de analítica para la segunda.

## Recopilar métricas

La recopilación de métricas es opcional. Proporciona un adaptador de métricas al factory para habilitarla. Este ejemplo utiliza la dependencia PHP de Prometheus incluida en el paquete, con almacenamiento en memoria. Guarda [delivery-metrics.php](https://docs.execkernel.org/examples/production/delivery-metrics.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\InMemory;

$registry = new CollectorRegistry(new InMemory(), false);
$engine = (new ExecKernelFactory())->build(metricsCollector: new PrometheusMetricsAdapter($registry));
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]), sessionId: 'order-1')->state;
try {
    $engine->choose($graph, $state, 20, 'en', sessionId: 'order-1');
} catch (ForbiddenEdgeException) {
}
$engine->choose($graph, $state, 10, 'en', sessionId: 'order-1');

$text = (new RenderTextFormat())->render($registry->getMetricFamilySamples());
foreach (explode("\n", $text) as $line) {
    if (preg_match('/^ek_navigation_(attempts|success|blocked)_total/', $line)) {
        echo $line, PHP_EOL;
    }
}
```

Ejecuta `php delivery-metrics.php` con `graphs/delivery-options.json`. Obtienes un intento y un bloqueo para la arista `20`, y un intento y un éxito para la arista `10`. Este ejemplo de uso directo del motor no persiste sesiones; aplaza y publica los eventos de éxito después de un guardado confirmado si eso es lo que deben representar tus contadores.

| Métrica | Significado |
| --- | --- |
| `ek_navigation_attempts_total` | Elecciones intentadas |
| `ek_navigation_success_total` | Transiciones correctas (`ek_navigation_total` cuenta lo mismo; no las sumes) |
| `ek_navigation_blocked_total` | Elecciones rechazadas por una regla |
| `ek_navigation_latency_ms`, `ek_render_latency_ms` | Duraciones en **milisegundos** |
| `ek_session_started_total`, `ek_session_finished_total` | Sesiones iniciadas y completadas |
| `ek_session_active_total` | Una métrica de tipo gauge de las sesiones que ha visto este listener y todavía sigue |
| `ek_session_duration_seconds`, `ek_graph_load_seconds` | Duraciones en **segundos** |

Los identificadores de sesión nunca se utilizan como etiquetas, lo que mantiene acotado el número de series. Mantén también acotadas tus propias etiquetas.

## Conocer el ámbito de una medición

`InMemory` significa que estos valores existen dentro de un proceso PHP. Con PHP-FPM, cada petición puede empezar desde cero y dos procesos de trabajo nunca comparten contadores. Para obtener totales de todo tu despliegue, utiliza almacenamiento compartido o exporta desde cada proceso, y expón el endpoint por tu cuenta. `/internal/metrics` de la API está deshabilitado por defecto y **no es accesible** en el despliegue Docker suministrado. En un host Slim personalizado de larga duración, proporciona explícitamente un `EndpointMetricsRegistry` a `createApp()` para registrar el colector y la ruta. La ruta no tiene una política de acceso automática; el [ejemplo de integración de métricas protegidas](https://docs.execkernel.org/examples/production/protected-internal-metrics.php) añade una protección independiente mediante token Bearer a la ruta realmente registrada. No la expongas a través del punto de entrada público de Docker.

Si también quieres señales como «tasa de errores superior al 25%», registra un monitor con `$engine->addMonitor(...)`: `ErrorRateMonitor`, `LatencyMonitor`, `ThroughputMonitor` y otros observan sin cambiar las decisiones, y envían sus resultados a su propio destino, no al adaptador de métricas. Utiliza [metrics-monitoring.php](https://docs.execkernel.org/examples/production/metrics-monitoring.php) con el [grafo de aprendizaje](https://docs.execkernel.org/examples/guides/learning-path.json) para ver las métricas y los resultados del monitor juntos: `php metrics-monitoring.php learning-path.json`.

![Las mediciones pertenecen al ámbito de recopilación configurado; un colector local en memoria no representa el total del despliegue.](https://docs.execkernel.org/docs-assets/production/metrics-scope-es.svg)

## Enviar eventos de analítica

Para preguntas de producto, ExecKernel define una estructura JSON, **Flow Analytics Event**. El motor nunca la emite por sí mismo: tu aplicación crea un evento cuando sabe que algo ha ocurrido realmente. Un buen momento es justo después de guardar una elección. El siguiente [ejemplo de construcción de eventos](https://docs.execkernel.org/examples/production/fae-event.php) ilustra el formato transmitido; en una integración real, el identificador y el instante proceden de la acción confirmada:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\Analytics\FlowAnalyticsEvent;

$event = new FlowAnalyticsEvent(
    sessionId: bin2hex(random_bytes(16)),
    flowId: 1001,
    eventType: 'edge_selected',
    nodeId: 1,
    edgeId: 10,
    context: [],
    metadata: ['graphCode' => 'delivery-options'],
    timestamp: new DateTimeImmutable('2026-01-15T10:00:00Z'),
);

echo json_encode($event->toArray()), PHP_EOL;
```

| `eventType` | Emítelo cuando | `edgeId` |
| --- | --- | --- |
| `flow_start`, `node_view`, `flow_end` | Se inicia un flujo, se muestra una pantalla, termina un flujo | `null` |
| `edge_visible`, `edge_selected` | Se muestra una opción, o se elige y guarda | Obligatorio |
| `flow_abandon` | Tu propia política determina que el usuario se ha ido | `null` |

`flowId` es el `graph_id` numérico del grafo, así que un grafo identificado solo por código necesita uno. `nodeId` en `edge_selected` es el nodo que ha dejado el usuario. Entregar el evento, eliminar duplicados y elegir un seudónimo para la sesión es responsabilidad de tu aplicación; si falla la entrega, reenvía el evento, nunca repitas la elección.

Para ver el flujo completo, descarga [fae-confirmed-activity.php](https://docs.execkernel.org/examples/production/fae-confirmed-activity.php) y su [grafo de aprendizaje con identidad numérica](https://docs.execkernel.org/examples/production/http-learning-path.json). Ejecuta `php fae-confirmed-activity.php http-learning-path.json ./var/analytics-sessions`. Crea dos eventos de selección confirmada y entrega uno de ellos una segunda vez; el receptor del ejemplo cuenta dos selecciones utilizando sus propias claves de evento. No emite una selección por una elección bloqueada. Este receptor elimina duplicados solo en memoria. Utiliza entrega y eliminación de duplicados persistentes en tu aplicación si necesitas esa garantía entre reinicios. Consulta el [esquema FAE](https://docs.execkernel.org/examples/production/fae-event-schema.json) para conocer su estructura.
