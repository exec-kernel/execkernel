---
title: "Logs y registros de auditoría"
description: "Conecta los destinos de diagnóstico y auditoría, sigue operaciones aceptadas y rechazadas y coordina sus registros con la persistencia confirmada."
---

Los logs de diagnóstico ayudan a explicar por qué una operación se ha comportado de cierta manera. Un registro de auditoría recoge actividad seleccionada asociada a una sesión: un inicio, una transición, una recuperación de sesión o una elección bloqueada. Disponer de ambos canales permite relacionar la causa de una incidencia con la acción que tu aplicación ha aceptado o rechazado.

ExecKernel ofrece interfaces distintas para esos propósitos. Tu aplicación elige los destinos y la política de conservación. El motor aporta campos operativos, como los identificadores de grafo, sesión, operación, nodo y arista; la implementación del logger o de auditoría decide cómo se guardan y consultan los registros.

## Conectar los dos canales

Un logger de diagnóstico implementa `LoggerAdapterInterface`. `Psr3LoggerAdapter` conecta esa interfaz con un logger PSR-3 que tu aplicación ya utilice. Le entrega el nivel, el mensaje y el contexto; no elige un archivo, rota los logs ni aplica otra política de privacidad a mensajes arbitrarios de la aplicación.

Un destino de auditoría implementa `AuditLoggerInterface::log(AuditEvent $event)`. Cada `AuditEvent` contiene un nombre de evento, un `ekCode` de auditoría, un `sessionId`, datos seleccionados en `data` y una marca temporal. Esta estructura permite almacenar la actividad separadamente de los mensajes de diagnóstico de texto libre.

El ejemplo completo incluye dos clases de aplicación pequeñas: `ProductionJsonLogger`, un logger PSR-3 que escribe líneas JSON, y `ProductionAuditLogger`, que serializa esos campos de `AuditEvent`. Una vez preparados los streams de escritura, se conectan así:

```php
    $logger = new Psr3LoggerAdapter(new ProductionJsonLogger($diagnosticStream));
    $audit = new ProductionAuditLogger($auditStream);
    $engine = (new ExecKernelFactory())->build(logger: $logger, auditLogger: $audit);
```

La factoría entrega los mismos colaboradores a los componentes del runtime que los necesitan. Configurar únicamente el logger de diagnóstico no instala también un destino de auditoría. Cuando no se proporciona un colaborador, la implementación nula correspondiente no genera salida.

El ejemplo utiliza `php://temp` en ambos streams para mostrar después sus registros en el informe. En tu aplicación, proporciona tu logger PSR-3 habitual y una implementación de auditoría conectada al almacenamiento elegido. `ArrayAuditLogger` también resulta útil para inspeccionar registros en memoria, pero conserva su contenido sólo mientras existe ese objeto.

## Coordinar la actividad completada con el guardado confirmado

Un registro de resultado indica que el motor ha completado la operación que lo produjo. Tu aplicación todavía puede necesitar guardar el estado devuelto. Si una entrada de auditoría debe describir una transición guardada, retrasa las observaciones de éxito hasta confirmar ese guardado.

Aquí retomamos la entrega diferida de [Eventos y listeners](https://docs.execkernel.org/es/extending/events-listeners/): al llamar al motor con `deferEvents: true`, se obtiene un `EngineResult` cuyo `eventBatch` puede publicarse o descartarse. El lote también retiene las observaciones de log, traza y auditoría de la operación para entregarlas. Es un objeto de entrega dentro del proceso; publicarlo no convierte el almacenamiento y la entrega externa en una única transacción.

El helper de la aplicación del ejemplo comprueba tanto el indicador `persisted` del almacén como el estado devuelto antes de publicar:

```php
function loggingConfirmResult(SessionStoreInterface $sessions, string $sessionId, EngineResult $result): void
{
    try {
        $saved = $sessions->save($sessionId, $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('The store did not confirm the requested state.');
        }
    } catch (Throwable $failure) {
        $result->eventBatch?->discard();
        throw $failure;
    }
    $result->eventBatch?->publish();
}
```

Si el guardado falla, el helper descarta el lote y propaga el error. Si se confirma, publica las observaciones. El mismo orden sirve para iniciar una sesión y para elegir una arista. Una operación rechazada lanza una excepción antes de devolver un resultado correcto; sus observaciones de diagnóstico siguen siendo útiles y se entregan sin publicar registros de transición exitosa.

El ejemplo presupone peticiones secuenciales para una misma sesión. Coordina las peticiones concurrentes con el enfoque explicado en [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/). Diferir los registros no protege por sí solo el guardado posterior de tu aplicación frente a otra petición.

## Seguir una elección rechazada y otra aceptada

Vamos a retomar el grafo de elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` abre una guía de lectura en el terminal `20`; la `102` abre la práctica en el terminal `30`, siempre que `practiceEnabled` sea verdadero. Esta decisión pequeña permite ver la diferencia entre intentar una elección y completar una transición.

El ejemplo completo inicia la sesión con `practiceEnabled: false`. Enviar la práctica provoca por tanto una `ForbiddenEdgeException`, cuyo código es `EK-SEC-NAV-002`. La aplicación conserva el estado guardado en el nodo `10` y puede ofrecer la guía. Para aceptar esa elección, utiliza el helper de guardado y publicación diferida:

```php
    $guide = $engine->choose(
        $graph, $start->state, 101, 'en',
        sessionId: $sessionId, timestamp: 1700000010,
        deferEvents: true, operationId: 'guide-confirmed',
    );
    loggingConfirmResult($sessions, $sessionId, $guide);
```

`sessionId` asocia la observación con la sesión de la aplicación. `operationId` distingue esta elección de la rechazada. El ejemplo utiliza identificadores de operación fijos y legibles para facilitar la comparación; una petición real necesita su propia identidad de operación, o puede utilizar la que genera el motor por defecto.

Estos campos seleccionados proceden de los dos registros de diagnóstico obtenidos en esa secuencia:

```json
[
  {
    "level": "warning",
    "message": "Condition blocked edge",
    "context": {
      "graph_code": "learning-path",
      "session_id": "learning-log-session",
      "operation_id": "practice-rejected",
      "event_phase": "diagnostic",
      "ek_code": "EK-RULE-003",
      "edge_id": 102
    }
  },
  {
    "level": "info",
    "message": "Navigation step",
    "context": {
      "graph_code": "learning-path",
      "session_id": "learning-log-session",
      "operation_id": "guide-confirmed",
      "event_phase": "result",
      "ek_code": "EK-ENGINE-NAVIGATION-STEP",
      "edge_id": 101
    }
  }
]
```

El aviso explica la condición bloqueada. El log de resultado describe la transición aceptada. `EK-RULE-003` identifica la observación de la regla; la excepción de navegación utiliza `EK-SEC-NAV-002`. Se relacionan por la sesión y la operación, por lo que no debes exigir que todas las capas comuniquen el mismo código.

El canal de auditoría describe la misma secuencia con su propio vocabulario:

| Operación | Registro de auditoría | Código de auditoría | Significado |
| --- | --- | --- | --- |
| `learning-start` | `SESSION_STARTED`, `NODE_VISITED` | `EK-AUD-100`, `EK-AUD-200` | Se guardó el estado inicial y se publicó su lote. |
| `practice-rejected` | `RULE_BLOCKED_EDGE` | `EK-AUD-300` | Diagnóstico de la elección bloqueada; no se publica un `EDGE_TAKEN` para ella. |
| `guide-confirmed` | `EDGE_TAKEN`, `NODE_VISITED` | `EK-AUD-201`, `EK-AUD-200` | La arista `101` llevó la sesión del nodo `10` al `20`. |
| `guide-confirmed` | `TERMINAL_REACHED`, `SESSION_TERMINATED` | `EK-AUD-202`, `EK-AUD-103` | El resultado confirmado alcanzó el nodo terminal. |

`AuditEvent::ekCode` clasifica el registro de auditoría. Sus `data` también pueden contener un `ek_code` del runtime, como `EK-RULE-003` dentro de `RULE_BLOCKED_EDGE`; conserva esa distinción al indexarlos. Las llamadas de auditoría del runtime requieren un identificador de sesión no vacío: proporciona `sessionId` explícitamente cuando necesites este registro mediante llamadas directas al motor.

## Conservar contexto suficiente para investigar

El recorrido integrado de observaciones del runtime selecciona metadatos operativos antes de enviar los registros a sus destinos. No reenvía contexto arbitrario de la sesión, historial, credenciales ni payloads completos. Es la política de exportación del motor; un mensaje de tu aplicación enviado directamente a `Psr3LoggerAdapter` sigue conteniendo lo que tu aplicación le haya entregado.

| Información | Utilidad al investigar | Tratamiento en tu aplicación |
| --- | --- | --- |
| `graph_code`, `graph_version` | Identificar la definición y revisión implicadas. | Consérvalos con la incidencia; el identificador numérico `flow_id` puede faltar. |
| `session_id` | Localizar actividad de una sesión. | Restringe acceso y conservación: puede identificar actividad aunque no incluya el nombre de una persona. |
| `operation_id` | Relacionar observaciones de un inicio, elección o recuperación. | Mantenlo separado del identificador de traza distribuida y de la revisión del estado guardado. |
| `observation_id`, `observation_sequence`, `event_phase` | Distinguir registros y su orden dentro de una operación; separar diagnóstico y resultado. | Consérvalos al adaptar los registros al servicio de logs. |
| `ek_code` e identificadores de nodo y arista | Localizar la comprobación fallida o el paso completado. | Prefiere estos campos estructurados a copiar textos de excepción o datos de negocio. |
| Contexto específico de la aplicación | Añadir un dato necesario para tu propia investigación. | Selecciona campos explícitos y decide cómo protegerlos antes de enviarlos al destino. |

La entrega de observaciones intenta registrar la información sin condicionar el resultado del runtime. Si un destino de auditoría lanza una excepción, el motor intenta enviar un registro `AUDIT_LOG_FAILURE` a ese mismo destino y suprime un segundo fallo. Ese intento no demuestra que se haya almacenado el registro original. Supervisa el destino por separado cuando perder registros de auditoría requiera atención operativa; la interfaz no proporciona un registro inmutable ni una garantía de cumplimiento normativo.

## Relacionar los logs HTTP con los registros del runtime

`ExecKernelLoggingMiddleware`, en la API, escribe un registro compacto de respuesta con `trace_id`, `endpoint` normalizado, `method`, `status` HTTP y un `ek_code` extraído de la respuesta de error cuando está disponible. Su destino predeterminado es `error_log` de PHP; una aplicación que integre el middleware puede proporcionar un callable como destino.

Ese registro HTTP permite saber qué petición devolvió qué resultado. No contiene todo el registro de auditoría del runtime ni el cuerpo de la petición. Utiliza el `X-Trace-Id` de la respuesta para localizar la entrada HTTP y los datos de correlación de tu aplicación para conectarla con las observaciones del motor. [Trazas y telemetría de errores](https://docs.execkernel.org/es/production/tracing-error-telemetry/) explica la diferencia entre ese identificador de petición y un contexto padre de OpenTelemetry.

## Ejemplo completo

[logging-audit.php](https://docs.execkernel.org/examples/production/logging-audit.php) incluye las dos implementaciones de destino, la composición del motor, el guardado confirmado y ambas elecciones. Utiliza la [definición learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json) sin cambios. Con el autoloader de tu aplicación disponible, puedes ejecutarlo opcionalmente así:

```sh
php logging-audit.php learning-path.json ./var/observability-sessions
```

El informe contiene el código de rechazo, el nodo guardado `20`, los logs de diagnóstico y los registros de auditoría. Las marcas temporales de observación son fijas para el ejemplo. El directorio de estados conserva la sesión; los streams de log de la demostración permanecen en memoria. Al adaptar la integración, sustitúyelos por los destinos que opera tu aplicación.
