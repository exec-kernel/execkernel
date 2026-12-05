---
title: Catálogo de eventos del runtime y del scheduler
description: Nombres canónicos, payloads de listeners, envelopes del scheduler, proyecciones del bridge y contratos de analítica.
---

Elige la familia de evento junto con su consumidor al seleccionar una suscripción. `FlowEventsDispatcher` entrega payloads runtime con nombre, acepta hechos tipados de un scheduler externo y transforma ciertas notificaciones runtime en objetos `ExecKernelEvent`. `FlowAnalyticsEvent` (FAE) tiene un contrato de analítica propio.

## Consumidores y envelopes

| Consumidor | Entrada | Identidad y tiempo |
| --- | --- | --- |
| Listener de `FlowEventsDispatcher` | El array de payload del evento suscrito. El nombre del evento es la clave de la suscripción. | Las operaciones runtime añaden `operation_id`, `runtime_event_id`, `event_sequence` y un `timestamp` entero. |
| Captura iniciada con `startCapture()` | `stopCapture(): array` devuelve filas con `event`, `payload`, `flow_id`, `session_id` y `timestamp`. | Los tres últimos campos de la fila admiten null. El payload anidado sigue siendo el del listener. Las capturas incluyen entregas de aliases. |
| Suscriptor del scheduler | `SchedulerEvent::toArray()` más campos de correlación del dispatcher. | El worker aporta `event_id` y `occurred_at`. El dispatcher marca el payload con `event_source: scheduler` y `event_phase: external`. |
| `EventBridgeInterface::publish(ExecKernelEvent $event): void` | Objeto tipado con `type`, `data` y propiedades de correlación. | El mapper runtime deriva `eventId` de la identidad runtime y del tipo del bridge. |
| `AnalyticsEmitterInterface::emit(FlowAnalyticsEvent $event): void` | Objeto de valor analítico cuyo `toArray()` utiliza claves camelCase. | `sessionId`, `flowId` numérico y `timestamp` pertenecen al contrato FAE. |

[Descarga los ejemplos de envelopes](../../examples/reference/events-catalogue-envelopes.json). El payload runtime y el objeto del bridge proceden del inicio de la misma sesión; los ejemplos de scheduler y FAE se construyeron mediante sus respectivos tipos públicos. La representación JSON del bridge enumera las propiedades del objeto y muestra el enum como su valor de cadena.

### Ámbito de suscripción y entrega

El dispatcher expone estos métodos; cada callback recibe un array de payload:

```php
on(string $event, callable $listener): void
onGraph(string $event, string $graphCode, callable $listener): void
onFlow(string $event, int $flowId, callable $listener): void
onSession(string $event, string $sessionId, callable $listener): void
```

`onGraph` utiliza el `graph_code` canónico; `onFlow` utiliza el identificador numérico heredado. La entrega visita listeners globales, de grafo, de flow y de sesión, en ese orden cuando existe su correlación, y después monitores y bridge. La entrega del alias sigue a la canónica. Se rechaza registrar o cambiar suscripciones durante una operación.

Los fallos de listeners y del bridge quedan aislados del resultado runtime completado. `onDeliveryFailure` permite observar el canal de entrega, evento y clase de excepción. Ese aislamiento no reintenta ni persiste la entrega.

Dentro de una operación, las notificaciones de resultado se retienen hasta completarla correctamente; una operación fallida descarta sus notificaciones de resultado y conserva las observaciones de diagnóstico. Un `RuntimeEventBatch` diferido expone `publish(): bool` y `discard(): bool`. La primera acción lo consume; las siguientes devuelven `false`. Un evento de resultado informa de un resultado lógico. La escritura durable en un almacén y la entrega externa requieren su propia confirmación.

El procedimiento de integración y publicación después de persistir se explica en [Eventos y listeners](https://docs.execkernel.org/es/extending/events-listeners/).

## Campos de operación runtime

Una operación runtime activa añade estos campos. Un dispatch genérico fuera de una operación no adquiere identidad de operación por utilizar un nombre de evento conocido.

| Campo | Tipo | Significado |
| --- | --- | --- |
| `graph_code` | `string` | Identidad canónica del grafo. |
| `graph_version` | `string\|null` | Revisión asociada a la operación. |
| `flow_id` | `int` cuando existe | Identidad numérica heredada del grafo. |
| `session_id` | `string\|null` | Correlación de sesión aportada a la operación. |
| `timestamp` | `int` | Tiempo Unix en segundos. |
| `operation_id` | `string` | ID de operación explícito no vacío o ID hexadecimal generado de 32 caracteres. |
| `operation_kind` | `string` | Etiqueta de operación, como `start` o `choose`. |
| `event_sequence` | `int` | Secuencia dentro de la operación, empezando en 1. |
| `runtime_event_id` | `string` | Identidad SHA-256 derivada del grafo, sesión, operación y secuencia. |
| `event_phase` | `result` o `diagnostic` | Indica si el evento afirma un resultado lógico u observa la operación. |
| `canonical_event` | `string` | Nombre original, también cuando el listener recibe su alias. |

Los payloads se copian como datos declarativos. Un campo `session` contiene la representación de dominio descrita en [Estado de sesión y contratos de serialización](https://docs.execkernel.org/es/reference/session-state-serialization/). No constituye un recibo del almacén.

Las tablas siguientes enumeran campos propios del evento además de los campos de operación. Los IDs de nodo y arista son enteros, `session` es un array y `available_edges` contiene IDs de arista. El runtime puede evaluar condiciones al preparar las opciones disponibles; por tanto, esas observaciones de condiciones también pueden producirse fuera de una transición seleccionada.

### Resultados de sesión y motor

| Evento canónico | Fase | Emisión y campos propios |
| --- | --- | --- |
| `engine.start` | Diagnóstico | Entrada en la operación de inicio; sin campos adicionales. |
| `engine.choose` | Diagnóstico | Entrada en la operación de elección; sin campos adicionales. |
| `engine.started` | Resultado | Inicio completado: `node`. |
| `runtime.session_started` | Resultado | Payload inicial: `session`, `node`, `payload_type`, `available_edges`, `lang`. |
| `session.created` | Resultado | Estado de dominio recién creado: `session`. |
| `engine.transitioned` | Resultado | Elección completada: `edge`, `from_node`, `to_node`, `session`. |
| `runtime.node_visited` | Resultado | Payload del nuevo nodo tras una elección: `node`, `payload_type`, `session`, `available_edges`. |
| `session.serialized` | Resultado | Hay una serialización del estado de dominio: `session`. Puede producirse en más de una capa runtime y no confirma un guardado. |
| `session.restored` | Resultado | Estado restaurado: `session`, `payload_type`. |
| `runtime.session_resumed` | Resultado | Payload reanudado: `session`, `node`, `payload_type`, `available_edges`, `lang`. |
| `terminal.reached`, `engine.terminal.reached` | Resultado | Un inicio o elección alcanzó un terminal: `node`, `outputs`, `session`. |
| `runtime.session_finished` | Resultado | Una elección alcanzó un nodo terminal: `node`, `session`. Reanudar una sesión terminal no emite este evento; empezar directamente en un terminal tampoco lo implica. |
| `payload.build` | Diagnóstico | Construcción del payload: `payload_type`, `duration_ms`, `node_id`. |
| `runtime.error_detected`, `runtime.fatal_error`, `engine.error` | Diagnóstico | Rutas que formatean errores: `error` y `exception`. Su presencia depende del camino que formatea el fallo. |

### Navegación y condiciones

| Evento canónico | Fase | Emisión y campos propios |
| --- | --- | --- |
| `navigation.start` | Diagnóstico | Comienza la transición: `current_node`, `selected_edge`. |
| `navigation.edge.validated` | Diagnóstico | La arista seleccionada tiene extremos válidos: `edge`, `from_node`, `to_node`. |
| `navigation.conditions.start` | Diagnóstico | Comienzan las condiciones de la arista elegida: `edge`, `conditions_total`. |
| `navigation.condition.pass` | Diagnóstico | Predicado aceptado: `node_id`, `edge`, `edge_id`, `rule`, `input`, `actual`, `result: true`, `reason: null`, `ek_code: null`, `duration_ms`. |
| `navigation.condition.fail` | Diagnóstico | Predicado rechazado: `session`, `node_id`, `edge`, `edge_id`, `rule`, `input`, `actual`, `result: false`, `reason`, `ek_code`, `context`, `duration_ms`. |
| `navigation.conditions.invalid` | Diagnóstico | Declaración temporal inválida: `edge`, `ek_code`, `rule`, `reason`. |
| `navigation.cycle.check` | Diagnóstico | Comprobación de ciclos: `edge` y el array de historial de aristas `history`. |
| `navigation.cycle.detected` | Diagnóstico | Ciclo rechazado: `edge`, `history`, `ek_code`. |
| `navigation.next_node.resolved` | Resultado | Destino resuelto: `edge`, `next_node`. |
| `navigation.session.updated` | Resultado | Estado candidato actualizado: `session`, `edge`, `from_node`, `to_node`, `terminal`. |
| `navigation.end` | Resultado | Payload de navegación completado: `payload_type`, `from_node`, `node`, `edge`, `latency_ms`. |

`input`, `actual`, `reason` y `context` de una condición dependen de la familia de regla. Son valores de diagnóstico; la arista elegida y su resultado siguen siendo campos separados.

### Observaciones temporales

| Evento canónico | Fase | Campos adicionales y significado |
| --- | --- | --- |
| `runtime.temporal.rule_evaluated` | Diagnóstico | `graph_version`, `node_id`, `edge_id`, `rule_index`, `rule`, `params`, `window_id` nullable, `allowed`, `reason`, `ek_code`, `evaluation_timezone`, `local_time`, `occurred_at`, `context_scope: candidate`. Informa de una evaluación del predicado con contexto candidato. |
| `runtime.session_expired` | Diagnóstico | `ek_code: EK-TIME-002`, `reason`, `graph_code`, `graph_version`, `node_id`, `created_at`, `last_activity_at`, `session_age`, `session_ttl`, `idle_age`, `idle_ttl`, `hard_expiration`, `observed_at`, `occurred_at`. Informa de caducidad observada por el runtime. |

`observed_at` es un instante entero; `occurred_at` es una cadena temporal UTC. `local_time` conserva el desplazamiento de la zona de evaluación. El resultado de un predicado temporal es independiente de que un scheduler informe de un disparo cron, apertura de ventana o caducidad observada por un worker.

### Límites del loader y de los monitores

El loader DSL también utiliza el dispatcher. Emite `graph.load.start`, `graph.load.nodes.indexed`, `graph.load.edges.indexed`, `graph.load.metadata.ready` y `graph.load.complete`, en ese orden, con el resumen de la carga completada: `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Esos nombres de etapa no constituyen spans temporales independientes alrededor de cada operación de indexación.

`graph_checksum_mismatch` aporta `checksum`, `expected_checksum`, `loader` y `graph_code`. `graph_invalid` aporta `flow_id` nullable, `ek_code`, `reason`, `loader` y, cuando existen, `graph_code` y `context` de la excepción. La correlación del loader puede incluir `session_id` y `timestamp` si quien lo invoca aporta `GraphLoadEventContext`; no implica una operación de sesión.

Los monitores configurados generan diagnósticos derivados `EK:monitor.*` mediante su salida de telemetría. `runtime.operation.outcome` es una observación privada de monitores y no puede enviarse mediante `dispatch` genérico. Consulta [Métricas y monitorización](https://docs.execkernel.org/es/production/metrics-monitoring/) para sus salidas y configuración.

## Contrato del scheduler externo

`SchedulerEvent` representa un hecho aportado por el worker real. Su constructor requiere:

```php
new SchedulerEvent(
    string $eventType,
    string $eventId,
    string $occurredAt,
    string $schedulerInstanceId,
    string $severity,
    array $context = [],
);
```

`eventType` debe ser uno de los 20 nombres de la tabla. Ambos identificadores deben ser cadenas no vacías sin espacios alrededor. La severidad es `info`, `warning`, `error` o `critical`; el constructor general no tiene severidad predeterminada.

`occurredAt` requiere un instante explícito con formato `YYYY-MM-DDTHH:MM:SSZ` o `YYYY-MM-DDTHH:MM:SS±HH:MM`. Aquí no se admiten fracciones de segundo. El objeto lo normaliza a UTC `Z` y expone el `timestamp` entero correspondiente.

Los métodos de fábrica producen los contextos siguientes. El sufijo `?` de la tabla indica que la fábrica admite null; la validación del contexto del constructor general no es un schema que exija todos los campos de las fábricas.

| Sufijo del evento tras `SCHED.` | Fábrica | Campos de contexto | Severidad de fábrica |
| --- | --- | --- | --- |
| `LIFECYCLE.START` | `lifecycleStart` | `version: string` | `info` |
| `LIFECYCLE.STOP` | `lifecycleStop` | `reason: string` | `info` |
| `LIFECYCLE.RESTART` | `lifecycleRestart` | `reason: string` | `info` |
| `LIFECYCLE.HEARTBEAT` | `lifecycleHeartbeat` | `uptime_seconds: int`, `queued_tasks: int` | `info` |
| `TASK.ENQUEUED` | `taskEnqueued` | `task_id: string`, `session_id: ?string`, `flow_code: ?string`, `node_id: ?int`, `edge_id: ?int`, `run_at: string`, `task_type: string` | `info` |
| `TASK.DISPATCHED` | `taskDispatched` | `task_id`, `session_id?`, `flow_code?`, `node_id?`, `edge_id?`, con los tipos anteriores | `info` |
| `TASK.COMPLETED` | `taskCompleted` | `task_id: string`, `duration_ms: int`, `result: string` | `info` |
| `TASK.RETRIED` | `taskRetried` | `task_id: string`, `retry: int`, `max_retries: int`, `reason: string` | `warning` |
| `TASK.TIMEOUT` | `taskTimeout` | `task_id: string`, `timeout_ms: int` | `warning` |
| `TASK.DROPPED` | `taskDropped` | `task_id: string`, `reason: string` | `warning` |
| `ERROR.TASK_FAILED` | `errorTaskFailed` | `task_id: string`, `session_id: ?string`, `error_code: string`, `message: string`, `retry: int`, `max_retries: int`, `metadata: array` opcional | `error` |
| `ERROR.INTERNAL` | `errorInternal` | `metadata: array` opcional | `error` |
| `ERROR.BACKEND_UNAVAILABLE` | `errorBackendUnavailable` | `metadata: array` opcional | `error` |
| `CRON.TRIGGER_FIRED` | `cronTriggerFired` | `trigger_id: string`, `scheduled_for: string`, `flow_code: ?string`, `session_id: ?string`, `metadata: array` | `info` |
| `TIME.WINDOW_OPENED` | `timeWindowOpened` | `flow_code: ?string`, `node_id: ?int`, `edge_id: ?int`, `window_id: ?string`, `from: ?string`, `to: ?string`, `metadata: array` opcional | `info` |
| `TIME.WINDOW_CLOSED` | `timeWindowClosed` | Los mismos campos que `TIME.WINDOW_OPENED` | `info` |
| `TIME.SESSION_EXPIRED` | `sessionExpired` | `session_id: string`, `flow_code: string`, `expired_at: string`, `reason: string`, `metadata: array` opcional | `info` |
| `BACKPRESSURE.APPLIED` | `backpressureApplied` | `reason: string`, `queued_tasks: int`, `limit: int`, `action: string` | `warning` |
| `BACKPRESSURE.RELEASED` | `backpressureReleased` | `queued_tasks: int` | `info` |
| `THROTTLING.APPLIED` | `throttlingApplied` | `reason: string`, `limit: int` | `warning` |

El contexto se copia como datos declarativos. Los IDs de sesión, grafo, tarea, ventana y trigger presentes y no nulos deben ser cadenas no vacías sin espacios alrededor; `node_id` y `edge_id` deben ser enteros reales. Si aparecen `flow_code` y `graph_code`, deben coincidir.

Los hechos cron requieren `trigger_id` y `scheduled_for`, y el instante programado no puede ser posterior a `occurredAt`. Los límites de una ventana son instantes explícitos y no pueden estar invertidos. Los hechos de caducidad requieren sesión, identidad de grafo, motivo y `expired_at` no posterior a `occurredAt`.

### Publicación y payload del listener

El punto de entrada tipado del dispatcher es:

```php
dispatchSchedulerEvent(
    SchedulerEvent $event,
    ?int $flowId = null,
    ?string $sessionId = null,
    ?int $timestamp = null,
): void
```

Rechaza la publicación dentro de una operación runtime activa. Un `timestamp` explícito debe coincidir con el del evento tipado; la correlación explícita de sesión debe coincidir con el contexto. `dispatch` genérico rechaza tanto los nombres `SCHED.*` como sus aliases de scheduler.

`SchedulerDispatcher` también ofrece publicadores por familia: `publishLifecycleEvent`, `publishTaskEvent`, `publishErrorEvent`, `publishTemporalEvent` y `publishBackpressureEvent`. Su validación de familia y los argumentos de correlación mantienen el límite del evento tipado.

Este es un payload completo de listener para un hecho de finalización:

```json
{
  "event_type": "SCHED.TASK.COMPLETED",
  "event_id": "sched-event-1",
  "occurred_at": "2026-01-01T00:00:02Z",
  "scheduler_instance_id": "worker-a",
  "severity": "info",
  "context": {
    "task_id": "task-1",
    "duration_ms": 15,
    "result": "accepted"
  },
  "event_source": "scheduler",
  "event_phase": "external",
  "canonical_event": "SCHED.TASK.COMPLETED",
  "session_id": "event-session",
  "timestamp": 1767225602
}
```

`SchedulerEvent::toArray()` termina en `context`. El dispatcher añade los demás campos, además de `graph_code` a partir del contexto cuando existe y `flow_id` cuando se aporta. No genera `operation_id`, `event_sequence` ni `runtime_event_id` para hechos del scheduler.

## Nombres canónicos y aliases

| Nombre canónico | Alias entregado |
| --- | --- |
| `navigation.next_node.resolved` | `navigator.transition` |
| `navigation.condition.pass` | `condition.evaluate` |
| `navigation.condition.fail` | `condition.evaluate` |
| `navigation.cycle.detected` | `cyclebreaker.block` |
| `SCHED.LIFECYCLE.START` | `scheduler_started` |
| `SCHED.LIFECYCLE.STOP` | `scheduler_stopped` |
| `SCHED.CRON.TRIGGER_FIRED` | `cron_trigger_fired` |
| `SCHED.TASK.ENQUEUED` | `task_scheduled` |
| `SCHED.TASK.COMPLETED` | `task_completed` |
| `SCHED.ERROR.TASK_FAILED` | `task_failed` |

Un alias conserva el payload, `canonical_event` y la identidad del evento. Suscribirse a ambos nombres observa dos entregas del mismo hecho. Los monitores y el mapper del bridge se ejecutan sólo para la entrega canónica.

## Proyección del bridge

`ExecKernelEvent` tiene las propiedades obligatorias `type: ExecKernelEventType`, `data: array`, `timestamp: int` y `sessionId: string`. Las propiedades opcionales tienen null por defecto: `graphCode: ?string`, `flowId: ?int`, `operationId: ?string`, `eventId: ?string`, `phase: ?string` y `sequence: ?int`.

El dispatcher sólo transforma eventos cuando dispone de ID de sesión y timestamp. La tabla describe ese mapper; un bridge también puede recibir eventos construidos explícitamente por otros productores.

| Origen runtime | Tipo del bridge | `data` |
| --- | --- | --- |
| `runtime.session_started`, `runtime.node_visited` | `node.enter` | `node_id: int`, `available_edges: int[]` |
| `runtime.session_resumed` | `session.resumed` | `node_id: int`, `available_edges: int[]` |
| `navigation.edge.validated` | `edge.evaluated` | `edge_id: int`, `source_node_id: int`, `target_node_id: int` |
| `navigation.condition.pass` | `condition.check` | `edge_id: int`, `rule: string`, `result: true` |
| `navigation.condition.fail` | `condition.check` y `condition.failed` | El check lleva `result: false`; el fallo lleva `edge_id`, `rule` y `reason: ?string`. |
| `payload.build` | `payload.built` | `payload_type: ?string`, `duration_ms: ?float` |
| `navigation.session.updated` | `edge.selected` y `session.updated` | Selección: `edge_id: int`. Actualización: `history: int[]` con el historial de aristas y `context: array`. Se requiere un array de sesión; la selección también requiere ID de arista entero. |
| `terminal.reached` | `terminal.reached` | `node_id: int`, `outputs: array` |
| `runtime.error_detected`, `runtime.fatal_error` | `engine.error` | `exception: string`, `message: ?string`, `context: array` |

Las transformaciones que requieren datos de nodo, arista o regla se omiten cuando faltan los valores necesarios. El mapper establece `eventId` como `runtime_event_id + ":" + type.value` cuando existe esa identidad runtime. Una condición fallida genera así dos identidades de bridge con la misma secuencia de operación. Copia la correlación de grafo, flow, operación, fase y secuencia; no transforma hechos del scheduler en estos tipos de bridge.

## Flow Analytics Event (FAE)

FAE es el contrato analítico expuesto por `FlowAnalyticsEvent` y `resources/schemas/execkernel_analytics_event_schema.json`. El mapper del dispatcher descrito antes no produce registros FAE automáticamente.

| Campo | Tipo y requisito |
| --- | --- |
| `sessionId` | Cadena UTF-8 obligatoria, no vacía y sin caracteres de control. |
| `timestamp` | Instante RFC 3339 obligatorio; el objeto PHP recibe `DateTimeImmutable`. Este formato puede conservar fracciones de segundo. |
| `flowId` | Entero obligatorio, también cuando los metadatos llevan un código canónico de grafo. |
| `nodeId` | Entero obligatorio. En `flow_abandon` identifica el último nodo conocido. |
| `eventType` | `flow_start`, `node_view`, `edge_visible`, `edge_selected`, `flow_end` o `flow_abandon`. |
| `edgeId` | Entero obligatorio para `edge_visible` y `edge_selected`; ausente o null en las demás variantes del schema. `toArray()` del objeto PHP incluye la clave con null en esas variantes. |
| `context`, `metadata` | Objetos JSON opcionales. La representación PHP emite objetos vacíos cuando no tienen contenido. Los valores anidados deben seguir siendo declarativos. |
| `metadata.graphCode`, `metadata.label` | Cadenas cuando existen. `graphCode` complementa a `flowId`. |

El schema rechaza propiedades adicionales en el nivel superior. Sus claves camelCase y sus nombres analíticos permanecen separados de los nombres runtime y del scheduler:

```json
{
  "sessionId": "event-session",
  "flowId": 7,
  "eventType": "node_view",
  "nodeId": 10,
  "edgeId": null,
  "context": {},
  "metadata": {"graphCode": "event-contract"},
  "timestamp": "2026-01-01T00:00:00+00:00"
}
```

Elegir un emisor o bridge establece el contrato del consumidor. El almacenamiento, los reintentos y las garantías de entrega externa dependen de la implementación conectada a ese consumidor.
