---
title: "Registros, auditoría y errores"
description: "Registra qué ha ocurrido en una sesión y encuentra la causa de una elección rechazada."
---

En el [ejemplo de entrega](../getting-started/first-graph.md), un usuario puede decir «No he podido elegir la entrega a domicilio». Quieres encontrar ese intento y saber por qué. Esta página conecta ExecKernel con tus registros y muestra qué buscar.

Hay tres canales, todos opcionales y silenciosos hasta que los proporcionas:

| Canal | Argumento del factory | Qué recibe |
| --- | --- | --- |
| Registro de diagnóstico | `logger` | Mensajes que explican qué ha hecho el motor |
| Registro de auditoría | `auditLogger` | Actividad estructurada por sesión: inicio, arista recorrida, arista bloqueada |
| Telemetría de errores | `errorTelemetryEmitter` | Un registro normalizado y filtrado de cada fallo |

## Conectarlos

`Psr3LoggerAdapter` se conecta a cualquier logger PSR-3 que ya utilices. Aquí uno sencillo imprime en pantalla y el registro de auditoría se mantiene en memoria. Guarda [delivery-logging.php](https://docs.execkernel.org/examples/production/delivery-logging.php) junto a `vendor/`:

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

Ejecuta `php delivery-logging.php`. La salida incluye estas líneas:

```text
warning | Condition blocked edge | op-delivery EK-RULE-003
rejected: EK-SEC-NAV-002
RULE_BLOCKED_EDGE EK-AUD-300
```

Es normal tener tres códigos para un mismo incidente: el registro describe la **regla** (`EK-RULE-003`), la excepción describe la **navegación rechazada** (`EK-SEC-NAV-002`) y la entrada de auditoría clasifica la **actividad** (`EK-AUD-300`). Los relacionan `session_id` y `operation_id`, así que proporciona ambos y mantenlos localizables.

## Registrar el éxito solo después de guardar

Un resultado correcto no significa que tu aplicación lo haya guardado. Si tu registro de auditoría debe contener únicamente transiciones guardadas, aplaza la publicación:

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

Este fragmento presupone tu almacén configurado y un estado actual conocido. Ordena los dos pasos; no los convierte en una única transacción ni protege frente a [peticiones concurrentes](../guides/concurrency.md). Para ver la secuencia completa, incluidos inicio, elección bloqueada y guardado confirmado, utiliza [logging-audit.php](https://docs.execkernel.org/examples/production/logging-audit.php) con el [grafo de aprendizaje](https://docs.execkernel.org/examples/guides/learning-path.json) de [Grafos almacenados en SQL](../guides/sql-backed-graphs.md):

```bash
php logging-audit.php learning-path.json ./var/logging-sessions
```

## Qué contienen los registros

Los registros integrados de diagnóstico y auditoría incluyen determinados identificadores operativos (grafo, sesión, operación, nodo, arista). No contienen un volcado de tu contexto, historial o payload. Trata los datos de loggers y listeners personalizados por separado y protege los identificadores según corresponda. Cualquier dato que **tú** envíes al mismo logger no se filtra.

La entrega se realiza en la medida de lo posible: un fallo del destino de diagnóstico o auditoría nunca cambia el resultado de una operación. Si la pérdida de entradas de auditoría importa, supervisa el propio destino. Esto no es un registro inmutable.

## Telemetría de errores y trazas

Pasa un emisor como `errorTelemetryEmitter` para enviar los fallos a un destino independiente:

| Emisor | Envía los errores a |
| --- | --- |
| `PsrLoggerErrorTelemetryEmitter` | Un logger |
| `OpenTelemetryErrorEmitter` | Tu tracer de OpenTelemetry |
| `WebhookErrorEmitter` | Un endpoint HTTP |
| `SDKEventBridgeEmitter` | Un puente de eventos |

Los mensajes se sustituyen por `ExecKernel error` y solo se conservan los campos conocidos. El factory también limita el volumen: por defecto, como máximo 50 errores por sesión en una ventana de 5 segundos, ignorando las severidades menores y suprimiendo repeticiones. El límite reside en un objeto, no se comparte entre tus servidores.

El [ejemplo de telemetría](https://docs.execkernel.org/examples/production/tracing-error-telemetry.php), ejecutado como `php tracing-error-telemetry.php learning-path.json`, muestra el registro de error normalizado junto al diagnóstico original.

Para las trazas, `OpenTelemetryTraceAdapter` vincula las observaciones al span que estaba activo cuando empezó la operación. Ten en cuenta que el span exportado se crea **cuando se entrega la observación**, así que su duración no es la de la operación del motor. Para medir una petición, envuélvela en tu propio span. La [función de integración con OpenTelemetry](https://docs.execkernel.org/examples/production/tracing-opentelemetry.php) espera que tu aplicación proporcione un tracer configurado que registre spans, el SDK y un exportador. No instala un exportador.

![La observación de ejecución y el span exportado posteriormente son intervalos de tiempo distintos.](https://docs.execkernel.org/docs-assets/production/tracing-export-time-es.svg)

## A través de HTTP

La API devuelve una cabecera `X-Trace-Id` (también `error.details.trace_id` en los errores) y escribe una línea de registro compacta por respuesta. Identifica una petición HTTP; no es un contexto de traza W3C.

Consulta el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) y la [referencia de configuración](https://docs.execkernel.org/es/reference/configuration-defaults-limits/) para conocer los contratos exactos.
