---
title: Catálogo de eventos de ejecución y planificación
description: Nombres canónicos de eventos, payloads de listeners, envoltorios del scheduler, proyecciones del bridge y contratos de eventos de analítica.
---

Contratos de los eventos de ejecución con nombre, los hechos externos del scheduler, los objetos del bridge y los Flow Analytics Events (FAE). Procedimiento de suscripción y publicación: [Reaccionar a eventos](https://docs.execkernel.org/es/extending/reacting-to-events/).

## Consumidores de eventos

| Consumidor | Entrada | Identidad y tiempo |
| --- | --- | --- |
| Un listener de `FlowEventsDispatcher` | El array de payload del evento al que está suscrito. El nombre del evento es la clave de suscripción. | Las operaciones de ejecución añaden `operation_id`, `runtime_event_id`, `event_sequence` y un `timestamp` entero. |
| Una captura iniciada mediante `startCapture()` | `stopCapture(): array` devuelve filas que contienen `event`, `payload`, `flow_id`, `session_id` y `timestamp`. | Los tres últimos campos de la fila admiten null. El payload anidado sigue siendo el payload del listener. Las capturas incluyen las entregas a alias. |
| Un suscriptor del scheduler | `SchedulerEvent::toArray()` más los campos de correlación del dispatcher. | El worker proporciona `event_id` y `occurred_at`. El dispatcher marca el payload con `event_source: scheduler` y `event_phase: external`. |
| `EventBridgeInterface::publish(ExecKernelEvent $event): void` | Un objeto tipado con `type`, `data` y propiedades de correlación. | El mapper de ejecución deriva `eventId` de la identidad de ejecución y el tipo del bridge. |
| `AnalyticsEmitterInterface::emit(FlowAnalyticsEvent $event): void` | Un objeto de valor de analítica cuyo `toArray()` utiliza claves camelCase. | `sessionId`, `flowId` numérico y `timestamp` pertenecen al contrato FAE. |

Descarga los [ejemplos de envoltorios (JSON)](https://docs.execkernel.org/examples/reference/events-catalogue-envelopes.json) para comparar un array de ejecución y su objeto del bridge con ejemplos independientes del scheduler y FAE.

### Ámbito de suscripción y entrega

Métodos del dispatcher (cada listener recibe un array de payload):

```php
on(string $event, callable $listener): void
onGraph(string $event, string $graphCode, callable $listener): void
onFlow(string $event, int $flowId, callable $listener): void
onSession(string $event, string $sessionId, callable $listener): void
```

`onGraph` utiliza el `graph_code` canónico; `onFlow` utiliza el identificador numérico antiguo. La entrega visita los listeners globales, de grafo, de flujo y de sesión en ese orden, cuando está disponible su correlación, y después los monitores y el bridge. La entrega a alias se realiza después de la entrega canónica. Se rechaza registrar o modificar suscripciones durante una operación.

Los fallos de entrega no sustituyen los resultados de ejecución. `onDeliveryFailure` observa el canal, el evento y la clase de excepción; no hay persistencia ni reintento automático.

Las notificaciones de resultados satisfactorios se retienen hasta completar la operación; las operaciones fallidas las descartan, pero conservan los diagnósticos. `RuntimeEventBatch::publish()/discard(): bool` diferido consume el lote una sola vez (las llamadas posteriores devuelven false). Los eventos de resultado no son confirmaciones de persistencia ni de entrega externa.

## Campos de operación de ejecución

Los campos de operación los añade una operación activa; el despacho genérico no crea ninguna.

| Campo | Tipo | Significado |
| --- | --- | --- |
| `graph_code` | `string` | Identidad canónica del grafo. |
| `graph_version` | `string\|null` | Revisión asociada a la operación. |
| `flow_id` | `int` cuando está disponible | Identidad numérica antigua del grafo. |
| `session_id` | `string\|null` | Correlación de sesión proporcionada a la operación. |
| `timestamp` | `int` | Tiempo Unix en segundos. |
| `operation_id` | `string` | ID de operación explícito no vacío o ID hexadecimal generado de 32 caracteres. |
| `operation_kind` | `string` | Etiqueta de operación, como `start` o `choose`. |
| `event_sequence` | `int` | Secuencia dentro de la operación, que comienza en 1. |
| `runtime_event_id` | `string` | Identidad SHA-256 derivada del grafo, la sesión, la operación y la secuencia. |
| `event_phase` | `result` o `diagnostic` | Indica si el evento afirma un resultado lógico o informa de una observación durante la operación. |
| `canonical_event` | `string` | Nombre original del evento, incluso cuando un listener recibe su alias. |

Los payloads contienen datos declarativos. Un campo llamado `session` contiene la representación de dominio descrita en [Contratos de estado y serialización de sesión](https://docs.execkernel.org/es/reference/session-state-serialization/). No es una confirmación del almacén.

Los campos específicos de cada evento amplían los campos de operación. Los ID de nodo y arista son enteros; `session` es un array; `available_edges` enumera los ID de arista. Las observaciones de condiciones pueden ocurrir durante la vista previa.

### Resultados de sesión y motor

| Evento | Fase | Se emite cuando | Campos adicionales |
| --- | --- | --- | --- |
| `engine.start` | Diagnóstico | Entrada en la operación de inicio. | Sin campos adicionales. |
| `engine.choose` | Diagnóstico | Entrada en la operación de elección. | Sin campos adicionales. |
| `engine.started` | Resultado | Se completa el inicio. | `node`. |
| `runtime.session_started` | Resultado | Payload inicial. | `session`, `node`, `payload_type`, `available_edges`, `lang`. |
| `session.created` | Resultado | Estado de dominio recién creado. | `session`. |
| `engine.transitioned` | Resultado | Se completa una elección. | `edge`, `from_node`, `to_node`, `session`. |
| `runtime.node_visited` | Resultado | Nuevo payload de nodo después de una elección. | `node`, `payload_type`, `session`, `available_edges`. |
| `session.serialized` | Resultado | Está disponible una serialización del estado de dominio. | `session`. Puede ocurrir en más de una capa de ejecución y no confirma el guardado. |
| `session.restored` | Resultado | Se ha restaurado el estado. | `session`, `payload_type`. |
| `runtime.session_resumed` | Resultado | Payload reanudado. | `session`, `node`, `payload_type`, `available_edges`, `lang`. |
| `terminal.reached` | Resultado | Un inicio o una elección alcanza un nodo terminal. | `node`, `outputs`, `session`. Ambas notificaciones terminales se emiten por separado; no son alias del dispatcher. |
| `engine.terminal.reached` | Resultado | Un inicio o una elección alcanza un nodo terminal. | `node`, `outputs`, `session`. Ambas notificaciones terminales se emiten por separado; no son alias del dispatcher. |
| `runtime.session_finished` | Resultado | Una elección alcanza un nodo terminal. | `node`, `session`. Reanudar una sesión terminal no emite este evento; empezar directamente en un nodo terminal tampoco lo implica. |
| `payload.build` | Diagnóstico | Construcción del payload. | `payload_type`, `duration_ms`, `node_id`. |
| `runtime.error_detected` | Diagnóstico | Una excepción de dominio se convierte en una respuesta de error. | `error` y `exception`. Su presencia depende de la ruta que formatea el fallo. |
| `runtime.fatal_error` | Diagnóstico | Un throwable ajeno al dominio se convierte en una respuesta de error fatal. | `error` y `exception`. Su presencia depende de la ruta que formatea el fallo. |
| `engine.error` | Diagnóstico | Un error de dominio o ajeno al dominio se convierte en una respuesta. | `error` y `exception`. Su presencia depende de la ruta que formatea el fallo. |

### Navegación y condiciones

| Evento | Fase | Se emite cuando | Campos adicionales |
| --- | --- | --- | --- |
| `navigation.start` | Diagnóstico | Comienza la transición. | `current_node`, `selected_edge`. |
| `navigation.edge.validated` | Diagnóstico | La arista seleccionada tiene extremos válidos. | `edge`, `from_node`, `to_node`. |
| `navigation.conditions.start` | Diagnóstico | Comienza la evaluación de condiciones de la arista seleccionada. | `edge`, `conditions_total`. |
| `navigation.condition.pass` | Diagnóstico | Predicado aceptado. | `node_id`, `edge`, `edge_id`, `rule`, `input`, `actual`, `result: true`, `reason: null`, `ek_code: null`, `duration_ms`. |
| `navigation.condition.fail` | Diagnóstico | Predicado rechazado. | `session`, `node_id`, `edge`, `edge_id`, `rule`, `input`, `actual`, `result: false`, `reason`, `ek_code`, `context`, `duration_ms`. |
| `navigation.conditions.invalid` | Diagnóstico | Declaración de condición temporal no válida. | `edge`, `ek_code`, `rule`, `reason`. |
| `navigation.cycle.check` | Diagnóstico | Comprobación de ciclos. | `edge` y el array del historial de aristas `history`. |
| `navigation.cycle.detected` | Diagnóstico | Ciclo rechazado. | `edge`, `history`, `ek_code`. |
| `navigation.next_node.resolved` | Resultado | Destino resuelto. | `edge`, `next_node`. |
| `navigation.session.updated` | Resultado | Estado candidato actualizado. | `session`, `edge`, `from_node`, `to_node`, `terminal`. |
| `navigation.end` | Resultado | Payload de navegación completado. | `payload_type`, `from_node`, `node`, `edge`, `latency_ms`. |

Los diagnósticos de condición `input`, `actual`, `reason` y `context` varían según la regla; la arista seleccionada y el resultado son campos independientes.

### Observaciones temporales

| Evento | Fase | Se emite cuando | Campos adicionales |
| --- | --- | --- | --- |
| `runtime.temporal.rule_evaluated` | Diagnóstico | Informa de la evaluación de un predicado sobre el contexto candidato. | `graph_version`, `node_id`, `edge_id`, `rule_index`, `rule`, `params`, `window_id` que admite null, `allowed`, `reason`, `ek_code`, `evaluation_timezone`, `local_time`, `occurred_at`, `context_scope: candidate`. |
| `runtime.session_expired` | Diagnóstico | Informa de la caducidad observada por el motor. | `ek_code: EK-TIME-002`, `reason`, `graph_code`, `graph_version`, `node_id`, `created_at`, `last_activity_at`, `session_age`, `session_ttl`, `idle_age`, `idle_ttl`, `hard_expiration`, `observed_at`, `occurred_at`. |

`observed_at` es un instante entero; `occurred_at` es una cadena de fecha y hora UTC. `local_time` conserva el desplazamiento de la zona horaria de evaluación. El resultado de un predicado temporal es independiente de que el scheduler informe de que se ha disparado un cron, se ha abierto una ventana temporal o un worker ha observado la caducidad de una sesión.

### Eventos del cargador

Las notificaciones de etapas del cargador DSL se emiten en el orden indicado a continuación. La correlación del cargador puede incluir `session_id` y `timestamp` cuando proporcionas `GraphLoadEventContext`; esto no implica una operación de sesión.

| Evento | Origen | Se emite cuando | Campos adicionales |
| --- | --- | --- | --- |
| `graph.load.start` | Cargador DSL | Informa de la etapa de inicio de carga. | `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Las cinco notificaciones del cargador DSL contienen el resumen de la carga completada, no los tiempos individuales de cada etapa. |
| `graph.load.nodes.indexed` | Cargador DSL | Informa de la etapa de indexación de nodos. | `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Las cinco notificaciones del cargador DSL contienen el resumen de la carga completada, no los tiempos individuales de cada etapa. |
| `graph.load.edges.indexed` | Cargador DSL | Informa de la etapa de indexación de aristas. | `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Las cinco notificaciones del cargador DSL contienen el resumen de la carga completada, no los tiempos individuales de cada etapa. |
| `graph.load.metadata.ready` | Cargador DSL | Informa de la etapa en la que los metadatos están preparados. | `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Las cinco notificaciones del cargador DSL contienen el resumen de la carga completada, no los tiempos individuales de cada etapa. |
| `graph.load.complete` | Cargador DSL | Informa de que se ha completado la carga. | `loader`, `nodes_count`, `edges_count`, `checksum`, `graph_code`, `graph_version` y `duration_ms`. Las cinco notificaciones del cargador DSL contienen el resumen de la carga completada, no los tiempos individuales de cada etapa. |
| `graph_checksum_mismatch` | Cargador | El checksum del grafo no coincide con el valor esperado. | `checksum`, `expected_checksum`, `loader` y `graph_code`. |
| `graph_invalid` | Cargador | La carga del grafo detecta una definición no válida. | `flow_id` que admite null, `ek_code`, `reason`, `loader` y, cuando están disponibles, `graph_code` y `context` de la excepción. |

Los monitores configurados envían diagnósticos derivados `EK:monitor.*` a su destino de telemetría. Consulta [Métricas y analítica](https://docs.execkernel.org/es/production/metrics-and-analytics/).

## SchedulerEvent

`SchedulerEvent` representa un hecho proporcionado por el worker real. El constructor requiere:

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

`eventType` debe ser uno de los 20 nombres indicados a continuación. Ambos identificadores deben ser cadenas no vacías sin espacios al principio ni al final. La severidad es `info`, `warning`, `error` o `critical`; el constructor general no tiene severidad predeterminada.

`occurredAt` requiere un instante explícito con formato `YYYY-MM-DDTHH:MM:SSZ` o `YYYY-MM-DDTHH:MM:SS±HH:MM`. Aquí no se admiten fracciones de segundo. El objeto lo normaliza a UTC `Z` y expone el `timestamp` entero correspondiente.

Todos los hechos del scheduler son notificaciones externas. Los métodos factory producen los contextos siguientes. Un sufijo `?` en esta tabla significa que el factory admite un valor null; la validación del contexto del constructor general no es un esquema que exija todos los campos de los factories.

| Evento | Severidad del factory | Hecho comunicado | Factory | Campos del contexto |
| --- | --- | --- | --- | --- |
| `SCHED.LIFECYCLE.START` | `info` | El scheduler se inicia. | `lifecycleStart` | `version: string` |
| `SCHED.LIFECYCLE.STOP` | `info` | El scheduler se detiene. | `lifecycleStop` | `reason: string` |
| `SCHED.LIFECYCLE.RESTART` | `info` | El scheduler se reinicia. | `lifecycleRestart` | `reason: string` |
| `SCHED.LIFECYCLE.HEARTBEAT` | `info` | El worker comunica su heartbeat. | `lifecycleHeartbeat` | `uptime_seconds: int`, `queued_tasks: int` |
| `SCHED.TASK.ENQUEUED` | `info` | Una tarea entra en la cola. | `taskEnqueued` | `task_id: string`, `session_id: ?string`, `flow_code: ?string`, `node_id: ?int`, `edge_id: ?int`, `run_at: string`, `task_type: string` |
| `SCHED.TASK.DISPATCHED` | `info` | Se despacha una tarea. | `taskDispatched` | `task_id`, `session_id?`, `flow_code?`, `node_id?`, `edge_id?`, con los tipos anteriores |
| `SCHED.TASK.COMPLETED` | `info` | Se completa una tarea. | `taskCompleted` | `task_id: string`, `duration_ms: int`, `result: string` |
| `SCHED.TASK.RETRIED` | `warning` | Se reintenta una tarea. | `taskRetried` | `task_id: string`, `retry: int`, `max_retries: int`, `reason: string` |
| `SCHED.TASK.TIMEOUT` | `warning` | Una tarea supera su tiempo de espera. | `taskTimeout` | `task_id: string`, `timeout_ms: int` |
| `SCHED.TASK.DROPPED` | `warning` | Se descarta una tarea. | `taskDropped` | `task_id: string`, `reason: string` |
| `SCHED.ERROR.TASK_FAILED` | `error` | Falla una tarea. | `errorTaskFailed` | `task_id: string`, `session_id: ?string`, `error_code: string`, `message: string`, `retry: int`, `max_retries: int` y `metadata: array` opcional |
| `SCHED.ERROR.INTERNAL` | `error` | El scheduler comunica un fallo interno. | `errorInternal` | `metadata: array` opcional |
| `SCHED.ERROR.BACKEND_UNAVAILABLE` | `error` | El scheduler comunica que un backend no está disponible. | `errorBackendUnavailable` | `metadata: array` opcional |
| `SCHED.CRON.TRIGGER_FIRED` | `info` | El worker comunica que se ha disparado un cron. | `cronTriggerFired` | `trigger_id: string`, `scheduled_for: string`, `flow_code: ?string`, `session_id: ?string`, `metadata: array` |
| `SCHED.TIME.WINDOW_OPENED` | `info` | Se abre una ventana temporal. | `timeWindowOpened` | `flow_code: ?string`, `node_id: ?int`, `edge_id: ?int`, `window_id: ?string`, `from: ?string`, `to: ?string` y `metadata: array` opcional |
| `SCHED.TIME.WINDOW_CLOSED` | `info` | Se cierra una ventana temporal. | `timeWindowClosed` | Los mismos campos que `TIME.WINDOW_OPENED` |
| `SCHED.TIME.SESSION_EXPIRED` | `info` | El worker comunica la caducidad de una sesión. | `sessionExpired` | `session_id: string`, `flow_code: string`, `expired_at: string`, `reason: string` y `metadata: array` opcional |
| `SCHED.BACKPRESSURE.APPLIED` | `warning` | Se aplica backpressure. | `backpressureApplied` | `reason: string`, `queued_tasks: int`, `limit: int`, `action: string` |
| `SCHED.BACKPRESSURE.RELEASED` | `info` | Se libera el backpressure. | `backpressureReleased` | `queued_tasks: int` |
| `SCHED.THROTTLING.APPLIED` | `warning` | Se aplica throttling. | `throttlingApplied` | `reason: string`, `limit: int` |

El contexto se copia como datos declarativos. Los ID de sesión, grafo, tarea, ventana y disparador que estén presentes y no sean null deben ser cadenas no vacías sin espacios al principio ni al final; `node_id` y `edge_id` deben ser enteros reales. Si aparecen simultáneamente `flow_code` y `graph_code`, deben coincidir.

Los hechos de cron requieren `trigger_id` y `scheduled_for`, y el instante programado no puede ser posterior a `occurredAt`. Los límites de una ventana temporal utilizan instantes explícitos y no pueden estar invertidos. Los hechos de caducidad requieren sesión, identidad de grafo, motivo y `expired_at` no posterior a `occurredAt`.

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

Rechaza la publicación dentro de una operación de ejecución activa. El `timestamp` explícito debe coincidir con el timestamp del evento tipado; la correlación explícita de sesión debe coincidir con el contexto. El `dispatch` genérico rechaza tanto los nombres `SCHED.*` como sus alias del scheduler.

`SchedulerDispatcher` también ofrece métodos de publicación específicos por familia: `publishLifecycleEvent`, `publishTaskEvent`, `publishErrorEvent`, `publishTemporalEvent` y `publishBackpressureEvent`. Su validación de familia y sus argumentos de correlación preservan el límite del evento tipado.

Payload completo del listener del scheduler:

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

`SchedulerEvent::toArray()` termina en `context`. El dispatcher añade los campos restantes, además de `graph_code` del contexto cuando está disponible y `flow_id` cuando se proporciona. No genera `operation_id`, `event_sequence` ni `runtime_event_id` para los hechos del scheduler.

## Proyección del bridge ExecKernelEvent

`ExecKernelEvent` tiene las propiedades requeridas `type: ExecKernelEventType`, `data: array`, `timestamp: int` y `sessionId: string`. Las propiedades opcionales tienen null como valor predeterminado: `graphCode: ?string`, `flowId: ?int`, `operationId: ?string`, `eventId: ?string`, `phase: ?string` y `sequence: ?int`.

El dispatcher solo proyecta eventos cuando dispone de ID de sesión y timestamp. La tabla siguiente describe ese mapper; un bridge también puede recibir eventos construidos explícitamente por otros productores.

| Origen en la ejecución | Tipo del bridge | `data` |
| --- | --- | --- |
| `runtime.session_started`, `runtime.node_visited` | `node.enter` | `node_id: int`, `available_edges: int[]` |
| `runtime.session_resumed` | `session.resumed` | `node_id: int`, `available_edges: int[]` |
| `navigation.edge.validated` | `edge.evaluated` | `edge_id: int`, `source_node_id: int`, `target_node_id: int` |
| `navigation.condition.pass` | `condition.check` | `edge_id: int`, `rule: string`, `result: true` |
| `navigation.condition.fail` | `condition.check` y `condition.failed` | La comprobación tiene `result: false`; el fallo tiene `edge_id`, `rule` y `reason: ?string`. |
| `payload.build` | `payload.built` | `payload_type: ?string`, `duration_ms: ?float` |
| `navigation.session.updated` | `edge.selected` y `session.updated` | Selección: `edge_id: int`. Actualización: `history: int[]` con el historial de aristas, y `context: array`. Se requiere un array de sesión; la selección también requiere un ID de arista entero. |
| `terminal.reached` | `terminal.reached` | `node_id: int`, `outputs: array` |
| `runtime.error_detected`, `runtime.fatal_error` | `engine.error` | `exception: string`, `message: ?string`, `context: array` |

Las proyecciones que requieren datos de nodo, arista o regla se omiten cuando el origen carece de los valores necesarios. El mapper asigna a `eventId` el valor `runtime_event_id + ":" + type.value` cuando existe esa identidad de ejecución. Por tanto, una condición fallida crea dos identidades del bridge con la misma secuencia de operación. Copia la correlación de grafo, flujo, operación, fase y secuencia; no convierte los hechos del scheduler en estos tipos del bridge.

## Flow Analytics Event (FAE)

FAE: `FlowAnalyticsEvent` y [esquema JSON](https://docs.execkernel.org/examples/production/fae-event-schema.json). El mapper del dispatcher descrito anteriormente no produce registros FAE automáticamente.

| Campo | Tipo y requisito |
| --- | --- |
| `sessionId` | Cadena UTF-8 no vacía requerida, sin caracteres de control. |
| `timestamp` | Instante RFC 3339 requerido; el objeto PHP recibe `DateTimeImmutable`. Este formato puede conservar fracciones de segundo. |
| `flowId` | Entero requerido, incluso cuando los metadatos contienen un código de grafo canónico. |
| `nodeId` | Entero requerido. Para `flow_abandon`, identifica el último nodo conocido. |
| `eventType` | `flow_start`, `node_view`, `edge_visible`, `edge_selected`, `flow_end` o `flow_abandon`. |
| `edgeId` | Entero requerido para `edge_visible` y `edge_selected`; ausente o null para las demás variantes del esquema. El `toArray()` del objeto PHP incluye una clave con valor null para esas variantes. |
| `context`, `metadata` | Objetos JSON opcionales. La representación PHP emite objetos vacíos cuando no tienen contenido. Los valores anidados deben seguir siendo declarativos. |
| `metadata.graphCode`, `metadata.label` | Cadenas cuando están presentes. `graphCode` complementa a `flowId`. |

El esquema rechaza propiedades adicionales de primer nivel. Sus claves camelCase y sus nombres de analítica se mantienen separados de los nombres de ejecución y del scheduler:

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

Las garantías de entrega, almacenamiento y reintento corresponden al consumidor configurado.

## Alias admitidos y formas antiguas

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

Un alias del dispatcher conserva el payload, `canonical_event` y la identidad del evento. Una proyección del bridge como `session.resumed` es un contrato de consumidor diferente, no un alias de `runtime.session_resumed`. Suscribirse a ambos nombres observa dos entregas del mismo hecho. Los monitores y la proyección del bridge solo se ejecutan para la entrega canónica.
