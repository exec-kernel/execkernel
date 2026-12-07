---
title: "Metrics and analytics"
description: "Count what the engine does and report completed steps to product analytics."
---

Returning to the [delivery graph](../getting-started/first-graph.md), this page answers two different questions. Operations asks "how often are choices failing?"; product asks "which delivery option do people pick?". Metrics serve the first, analytics events the second.

## Collect metrics

Metrics collection is optional. Give the factory a metrics adapter to enable it. This example uses the Prometheus PHP dependency included in the package, with in-memory storage. Save [delivery-metrics.php](https://docs.execkernel.org/examples/production/delivery-metrics.php) beside `vendor/`:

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

Run `php delivery-metrics.php` with `graphs/delivery-options.json`. You get one attempt and one block for edge `20`, and one attempt and one success for edge `10`. This direct engine example does not persist sessions; defer and publish success events after a confirmed save if that is what your counters must represent.

| Metric | Meaning |
| --- | --- |
| `ek_navigation_attempts_total` | Choices attempted |
| `ek_navigation_success_total` | Successful transitions (`ek_navigation_total` counts the same; do not add them) |
| `ek_navigation_blocked_total` | Choices rejected by a rule |
| `ek_navigation_latency_ms`, `ek_render_latency_ms` | Durations in **milliseconds** |
| `ek_session_started_total`, `ek_session_finished_total` | Sessions started and completed |
| `ek_session_active_total` | A gauge of sessions this listener has seen and still tracks |
| `ek_session_duration_seconds`, `ek_graph_load_seconds` | Durations in **seconds** |

Session ids are never labels, which keeps the number of series bounded. Keep your own labels bounded too.

## Know the scope of a number

`InMemory` means these values exist inside one PHP process. Under PHP-FPM each request may start from zero, and two workers never share counts. For totals across your deployment, use shared storage or export from every process, and expose the endpoint yourself. The API's `/internal/metrics` is disabled by default and is **not reachable** in the supplied Docker deployment. In a custom long-lived Slim host, explicitly supply an `EndpointMetricsRegistry` to `createApp()` to register the collector and route. The route has no automatic access policy; the [protected metrics integration example](https://docs.execkernel.org/examples/production/protected-internal-metrics.php) attaches a separate Bearer-token guard to the actual registered route. Do not expose it through the public Docker ingress.

If you also want signals such as "error rate above 25%", register a monitor with `$engine->addMonitor(...)`: `ErrorRateMonitor`, `LatencyMonitor`, `ThroughputMonitor` and others observe without changing decisions, and send their output to their own sink, not to the metrics adapter. Use [metrics-monitoring.php](https://docs.execkernel.org/examples/production/metrics-monitoring.php) with the [learning-path graph](https://docs.execkernel.org/examples/guides/learning-path.json) to see metrics and monitor output side by side: `php metrics-monitoring.php learning-path.json`.

![Measurements belong to the configured collection scope; a local in-memory collector is not a deployment-wide aggregate.](https://docs.execkernel.org/docs-assets/production/metrics-scope-en.svg)

## Send analytics events

For product questions ExecKernel defines a JSON shape, the **Flow Analytics Event**. The engine never emits it by itself: your application creates one when it knows something really happened. A good moment is right after saving a choice. The following [event construction example](https://docs.execkernel.org/examples/production/fae-event.php) illustrates the wire shape; in a real integration the ID and timestamp come from the confirmed action:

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

| `eventType` | Emit it when | `edgeId` |
| --- | --- | --- |
| `flow_start`, `node_view`, `flow_end` | A flow starts, a screen is shown, a flow ends | `null` |
| `edge_visible`, `edge_selected` | An option is shown, or chosen and saved | Required |
| `flow_abandon` | Your own policy decides the user left | `null` |

`flowId` is the graph's numeric `graph_id`, so a graph identified only by code needs one. `nodeId` on `edge_selected` is the node the user left. Delivering the event, removing duplicates and choosing a pseudonym for the session are your application's job; if delivery fails, resend the event, never repeat the choice.

For the complete workflow, download [fae-confirmed-activity.php](https://docs.execkernel.org/examples/production/fae-confirmed-activity.php) and its [learning-path graph with numeric identity](https://docs.execkernel.org/examples/production/http-learning-path.json). Run `php fae-confirmed-activity.php http-learning-path.json ./var/analytics-sessions`. It creates two confirmed selection events and delivers one a second time; the example receiver counts two selections using its own event keys. It does not emit a selection for a blocked choice. This receiver deduplicates in memory only. Use durable application-level delivery and deduplication if you need that guarantee across restarts. See the [FAE schema](https://docs.execkernel.org/examples/production/fae-event-schema.json) for the envelope.
