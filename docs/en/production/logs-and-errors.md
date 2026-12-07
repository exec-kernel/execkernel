---
title: "Logs, audit and errors"
description: "Record what happened to a session and find the cause of a rejected choice."
---

In the [delivery example](../getting-started/first-graph.md), a user may say "I could not choose home delivery". You want to find that attempt and see why. This page connects ExecKernel to your logs and shows what to search for.

There are three channels, each optional and silent until you provide it:

| Channel | Factory argument | What it receives |
| --- | --- | --- |
| Diagnostic log | `logger` | Messages explaining what the engine did |
| Audit trail | `auditLogger` | Structured activity per session: started, edge taken, edge blocked |
| Error telemetry | `errorTelemetryEmitter` | A normalized, filtered record of each failure |

## Connect them

`Psr3LoggerAdapter` plugs into any PSR-3 logger you already use. Here a tiny one prints to the screen, and the audit trail stays in memory. Save [delivery-logging.php](https://docs.execkernel.org/examples/production/delivery-logging.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Observability\ArrayAuditLogger;
use ExecKernel\Observability\Psr3LoggerAdapter;

$psr = new class extends Psr\Log\AbstractLogger {
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        echo $level, ' | ', $message, ' | ', $context['operation_id'] ?? '-', ' ', $context['ek_code'] ?? '', PHP_EOL;
    }
};
$audit = new ArrayAuditLogger();
$engine = (new ExecKernelFactory())->build(logger: new Psr3LoggerAdapter($psr), auditLogger: $audit);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$state = $engine->start(
    $graph, 'en', new Context(['delivery_available' => false]),
    sessionId: 'order-1', operationId: 'op-start',
)->state;

try {
    $engine->choose($graph, $state, 20, 'en', sessionId: 'order-1', operationId: 'op-delivery');
} catch (ForbiddenEdgeException $e) {
    echo 'rejected: ', $e->ekCode, PHP_EOL;
}

foreach ($audit->events() as $event) {
    echo $event->event, ' ', $event->ekCode, PHP_EOL;
}
```

Run `php delivery-logging.php`. The output includes these lines:

```text
warning | Condition blocked edge | op-delivery EK-RULE-003
rejected: EK-SEC-NAV-002
RULE_BLOCKED_EDGE EK-AUD-300
```

Three codes for one incident is expected: the log describes the **rule** (`EK-RULE-003`), the exception describes the **rejected navigation** (`EK-SEC-NAV-002`) and the audit entry classifies the **activity** (`EK-AUD-300`). What ties them together is `session_id` and `operation_id`, so pass both and keep them searchable.

## Record success only after saving

A successful result does not mean your application has saved it. If your audit trail must only contain saved transitions, defer publication:

```php
$result = $engine->choose($graph, $state, 10, 'en', sessionId: 'order-1', deferEvents: true);

try {
    $saved = $store->save('order-1', $result->state);
    if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
        throw new RuntimeException('State was not saved.');
    }
} catch (Throwable $e) {
    $result->eventBatch?->discard();
    throw $e;
}
$result->eventBatch?->publish();
```

This fragment assumes your configured store and the known current state. It orders the two steps; it does not make them one transaction, and it does not protect against [concurrent requests](../guides/concurrency.md). For the complete sequence including start, blocked choice and confirmed save, use [logging-audit.php](https://docs.execkernel.org/examples/production/logging-audit.php) with the [learning-path graph](https://docs.execkernel.org/examples/guides/learning-path.json) from [SQL-backed graphs](../guides/sql-backed-graphs.md):

```bash
php logging-audit.php learning-path.json ./var/logging-sessions
```

## What the records contain

The built-in diagnostic and audit records carry selected operational identifiers (graph, session, operation, node, edge). They are not a dump of your context, history or payload. Treat custom logger and listener data separately and protect identifiers as appropriate. Anything **you** send to the same logger is not filtered.

Delivery is best effort: a failing log or audit destination never changes the result of an operation. If missing audit entries matter, monitor the destination itself. This is not an immutable ledger.

## Error telemetry and tracing

Pass an emitter as `errorTelemetryEmitter` to send failures to a separate destination:

| Emitter | Sends errors to |
| --- | --- |
| `PsrLoggerErrorTelemetryEmitter` | A logger |
| `OpenTelemetryErrorEmitter` | Your OpenTelemetry tracer |
| `WebhookErrorEmitter` | An HTTP endpoint |
| `SDKEventBridgeEmitter` | An event bridge |

Messages are replaced with `ExecKernel error` and only known fields are kept. The factory also limits volume: by default, at most 50 errors per session in a 5-second window, ignoring minor severities and suppressing repeats. The limit lives in one object, not across your servers.

The [telemetry example](https://docs.execkernel.org/examples/production/tracing-error-telemetry.php), run as `php tracing-error-telemetry.php learning-path.json`, shows the normalized error record alongside the original diagnostic.

For traces, `OpenTelemetryTraceAdapter` links observations to the span that was active when the operation started. Note that the exported span is created **when the observation is delivered**, so its duration is not the duration of the engine operation. To time a request, wrap it in your own span. The [OpenTelemetry integration function](https://docs.execkernel.org/examples/production/tracing-opentelemetry.php) expects your application to supply a configured recording tracer, SDK and exporter. It does not install an exporter.

![Runtime observation and later export span are different timing intervals.](https://docs.execkernel.org/docs-assets/production/tracing-export-time-en.svg)

## Over HTTP

The API returns an `X-Trace-Id` header (also `error.details.trace_id` on errors) and writes one compact log line per response. It identifies an HTTP request; it is not a W3C trace context.

See the [event catalogue](https://docs.execkernel.org/reference/events-catalogue/) and [configuration reference](https://docs.execkernel.org/reference/configuration-defaults-limits/) for precise contracts.
