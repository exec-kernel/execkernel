---
title: "Códigos de error y excepciones"
description: "Códigos del core, contexto de excepciones, representaciones SDK y correspondencias HTTP explícitas de la API independiente."
---

Un error de ExecKernel identifica una operación fallida, pero su representación depende de la interfaz utilizada por tu aplicación. El core expone excepciones de dominio; los SDK normalizan fallos locales o remotos; los adaptadores HTTP eligen estados y campos de respuesta. Empieza por la interfaz observada y `ek_code`/`code`; después consulta el contexto asociado.

## Campos y conversión de excepciones del core

Las excepciones del core derivan de `ExecKernel\Exception\ExecKernelException`.

| Miembro | Contrato |
| --- | --- |
| `ekCode: string` | Identificador readonly de ExecKernel, como `EK-STATE-007`. |
| `getMessage(): string` | Explicación aportada por el productor; no la parsees como identificador estable. |
| `context: array` | Datos asociados readonly. Sus campos dependen de la excepción y del punto que la produce. |
| `severity: string` | Severidad readonly: valor explícito, valor del catálogo o valor de reserva por familia. |
| `hint: ?string` | Pista de recuperación readonly opcional. |
| `httpStatus(): int` / `getCode()` | Estado entero de la excepción, `400` por defecto salvo sobrescritura. No es `ekCode` ni determina el mapeo HTTP de todos los adaptadores. |

Las severidades son `INFO`, `WARNING`, `RULE_FAILURE`, `BLOCKER` y `FATAL`. Describen la clasificación de dominio; no prescriben un reintento, una salida del proceso ni un estado HTTP universal.

`ExecKernel::toErrorResponse` convierte una excepción del core en `{"error": …}` con `ek_code`, `message`, `severity`, `context`, `hint` y un `timestamp` Unix. También emite observaciones del error. Por ejemplo, convertir `SessionNotFoundException('session-ref')` en el timestamp `1700000000` produce:

```json
{
  "error": {
    "ek_code": "EK-SESSION-001",
    "message": "Session not found.",
    "severity": "BLOCKER",
    "context": {"session_id": "session-ref"},
    "hint": null,
    "timestamp": 1700000000
  }
}
```

El mensaje conserva el texto aportado por el core. Para otro `Throwable`, esta conversión utiliza `EK-INT-999`, severidad `FATAL` y la clase de excepción en el contexto, con un mensaje genérico.

`ExceptionFactory::fromCode(string $code, array $context = []): ExecKernelException` y `fromArray(array $data): ExecKernelException` reconstruyen errores. Solo se utiliza una excepción concreta si conserva fielmente código, mensaje, metadatos y contexto; en otro caso se devuelve `GenericExecKernelException`. Los alias `ek_code`, `ekCode` y `code` deben coincidir cuando aparecen en un envelope recibido. En esta fábrica, los códigos inválidos o contradictorios se convierten en `EK-SYS-001`.

Los fallos de constructor y configuración también pueden ser `InvalidArgumentException`, `TypeError` o `ValueError` ordinarios de PHP. No adquieren un código de dominio por el mero hecho de producirse durante una integración.

## Catálogo central

Estas tablas cubren las entradas de `ErrorCatalog::get()`. Los significados describen la interpretación por defecto del catálogo, y los tipos asociados identifican constructores que utilizan esos códigos. Un código no tiene por qué corresponder a una sola clase o productor; tras las tablas se detallan otros usos de validación y diferencias de contexto.

Puedes descargar el [catálogo e índice de excepciones](https://docs.execkernel.org/examples/reference/error-codes-exceptions.json) para consultar mensajes exactos y buscar clases. La presencia en el catálogo no implica que todos los adaptadores emitan o reconstruyan una clase específica para ese código.

### Validación e importación de grafos

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-VALID-001` | Error general de validación. | `FATAL` | `EmptyGraphException`, `FlowConfigurationException`, `GraphValidationException`, `InvalidMetadataException`, `InvalidNodeTypeException` |
| `EK-VALID-002` | Estructura del grafo incoherente. | `FATAL` | `InconsistentGraphException` |
| `EK-VALID-003` | Validación estricta no cumplida. | `FATAL` | `StrictValidationException` |
| `EK-GRAPH-001` | El grafo no contiene un nodo raíz. | `FATAL` | `MissingRootError`, `MissingRootException` |
| `EK-GRAPH-002` | El grafo contiene múltiples nodos raíz. | `FATAL` | `MultipleRootsException` |
| `EK-GRAPH-003` | Nodo duplicado en el grafo. | `FATAL` | `DuplicateNodeIdException` |
| `EK-GRAPH-004` | Edge duplicado en el grafo. | `FATAL` | `DuplicateEdgeIdException` |
| `EK-GRAPH-005` | Edge duplicado entre nodos. | `FATAL` | `DuplicateEdgeException` |
| `EK-GRAPH-006` | Edge apunta a un nodo inexistente. | `FATAL` | `BrokenReferenceException` |
| `EK-GRAPH-007` | Nodo terminal con edges salientes. | `FATAL` | `TerminalNodeHasEdgesException` |
| `EK-GRAPH-008` | Nodo inaccesible desde el root. | `FATAL` | `UnreachableNodeException` |
| `EK-GRAPH-060` | Versión de grafo o DSL incompatible con el motor. | `FATAL` | `VersionCompatibilityException` |
| `EK-IMPORT-001` | Nodo sin ID válido en el schema. | `FATAL` | `ImporterMissingNodeIdException` |
| `EK-IMPORT-002` | Edge apunta a un nodo inexistente en el schema. | `FATAL` | `ImporterBrokenEdgeReferenceException`, `UnknownNodeError` |
| `EK-IMPORT-003` | Tipo de regla no soportado en el schema. | `FATAL` | `ImporterUnsupportedRuleException` |
| `EK-IMPORT-004` | Terminal output inválido en el schema. | `FATAL` | `ImporterInvalidTerminalOutputException`, `InvalidTerminalError` |
| `EK-IMPORT-005` | Schema JSON malformado. | `FATAL` | `ImporterMalformedSchemaException` |

### Carga, presentación y salidas

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-META-001` | Metadata duplicado para el nodo e idioma. | `WARNING` | `DuplicateMetadataException` |
| `EK-META-002` | Label duplicado para el edge e idioma. | `WARNING` | `DuplicateLabelException` |
| `EK-META-003` | Idioma no reconocido. | `WARNING` | `UnknownLanguageException` |
| `EK-META-004` | Metadatos o etiqueta requeridos no disponibles. | `WARNING` | `MissingLabelException`, `MissingMetadataException`, `NodeMetadataMissingException` |
| `EK-WARN-033` | Elemento deprecado detectado en export/import. | `WARNING` | Entrada de catálogo |
| `EK-OUTPUT-001` | Nodo no terminal con outputs definidos. | `FATAL` | `NonTerminalOutputException` |
| `EK-OUTPUT-002` | Output inválido o no definido. | `FATAL` | `InvalidOutputException`, `InvalidOutputFormatException`, `MissingOutputException` |
| `EK-LOADER-001` | ArrayGraphLoader inválido. | `FATAL` | `LoaderInvalidArrayException` |
| `EK-LOADER-002` | Error en la consulta SQL del loader. | `FATAL` | `SqlLoaderQueryException` |
| `EK-LOADER-003` | Schema SQL roto o incompatible. | `FATAL` | `BrokenSqlSchemaException` |
| `EK-LOADER-004` | Error parseando importador o DSL. | `FATAL` | `ImporterParseException`, `MermaidSyntaxError` |

### Reglas y sintaxis temporal

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-RULE-001` | Tipo de regla desconocido. | `RULE_FAILURE` | `UnknownRuleTypeException` |
| `EK-RULE-002` | Regla mal formada. | `RULE_FAILURE` | `InvalidRuleFormatException` |
| `EK-RULE-003` | Condiciones del edge no satisfechas. | `BLOCKER` | `ConditionEvaluationException`, `EdgeConditionBlockedException` |
| `EK-RULE-004` | Condición con referencia rota; también timeout de evaluación de regla. | `RULE_FAILURE` | `BrokenConditionReferenceException`, `RuleEvaluationTimeoutException` |
| `EK-RULE-006` | Circuit breaker abierto para reglas. | `RULE_FAILURE` | `RuleCircuitOpenException` |
| `EK-RULE-021` | Error en la ejecución del sandbox. | `RULE_FAILURE` | `SandboxRuntimeException` |
| `EK-RULE-022` | El sandbox devolvió un valor inválido. | `RULE_FAILURE` | `SandboxInvalidReturnException` |
| `EK-FATAL-003` | Sandbox no disponible. | `FATAL` | `SandboxDriverUnavailableException` |
| `EK-DSL-001` | Sintaxis Time DSL inválida. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-002` | Encabezado de bloque Time DSL inválido. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-003` | Bloque Time DSL sin cierre. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-004` | No se puede mezclar cron con reglas de ventana temporal. | `RULE_FAILURE` | Entrada de catálogo |
| `EK-DSL-005` | Cron no admite reglas adicionales. | `RULE_FAILURE` | Entrada de catálogo |
| `EK-DSL-006` | Rango de fechas inválido en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-007` | Rango de horas inválido en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-008` | Día de la semana inválido en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-009` | Rango de edad de sesión inválido en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-010` | Expresión Time DSL desconocida. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-011` | Fecha inválida en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-012` | Hora inválida en Time DSL. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-013` | Edge desconocido para Time DSL. | `RULE_FAILURE` | `TimeDslException` |

### Navegación, sesiones y persistencia

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-CYCLE-002` | Self-loop directo detectado en el grafo. | `BLOCKER` | `DirectCycleException` |
| `EK-CYCLE-003` | Riesgo de bucle infinito detectado. | `BLOCKER` | `InfiniteLoopRiskException` |
| `EK-SELECT-001` | Selección de edge inválida para el estado actual. | `BLOCKER` | `EdgeNotAllowedException`, `EdgeNotFoundException`, `InvalidEdgeSelectionException` |
| `EK-SELECT-002` | Nodo destino no corresponde. | `BLOCKER` | `InvalidNodeSelectionException`, `NodeNotFoundException` |
| `EK-SELECT-003` | No se seleccionó un edge. | `BLOCKER` | `MissingSelectionException` |
| `EK-CYCLE-001` | Este edge ya fue utilizado en la sesión. | `BLOCKER` | `EdgeReuseException` |
| `EK-SESSION-001` | Sesión no encontrada. | `BLOCKER` | `SessionNotFoundException` |
| `EK-SESSION-002` | El estado de sesión está corrupto. | `FATAL` | `InvalidSessionStateException`, `SessionStateCorruptedException` |
| `EK-SESSION-003` | Clave de contexto no disponible. | `BLOCKER` | `ContextAccessException`, `ContextKeyMissingException` |
| `EK-STATE-004` | No se puede continuar desde un nodo terminal. | `BLOCKER` | `TerminalNodeTransitionException` |
| `EK-STATE-007` | Conflicto al persistir SessionState. | `BLOCKER` | `SessionPersistenceConflictException` |
| `EK-LOCK-001` | No se pudo adquirir lock de sesión. | `BLOCKER` | `SessionLockNotAcquiredException` |
| `EK-RACE-001` | Doble navegación concurrente detectada. | `BLOCKER` | `ConcurrentNavigationException` |

### Seguridad y rendimiento

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-PERF-001` | Tiempo de ejecución de nodo o navegación excedido. | `BLOCKER` | `NavigationTimeExceededException`, `NodeExecutionTimeExceededException` |
| `EK-PERF-002` | Regla de usuario demasiado lenta. | `BLOCKER` | `UserRuleTooSlowException` |
| `EK-PERF-003` | Tamaño de payload o número de entradas de contexto excedido. | `BLOCKER` | `ContextLimitExceededException`, `PayloadTooLargeException` |
| `EK-SEC-NAV-001` | Edge inválido para el nodo actual. | `BLOCKER` | `InvalidEdgeException` |
| `EK-SEC-NAV-002` | Edge bloqueado por condiciones de seguridad. | `BLOCKER` | `ForbiddenEdgeException` |
| `EK-SEC-CYC-001` | Edge repetido en la sesión. | `BLOCKER` | `CycleBreakerViolationException` |
| `EK-SEC-CON-001` | Regla inválida o fallida. | `RULE_FAILURE` | `RuleFailureException` |
| `EK-SEC-CTX-001` | Clave de contexto inválida o prohibida. | `BLOCKER` | `InvalidContextKeyException` |
| `EK-SEC-LOD-001` | Estructura del grafo inválida o corrupta. | `FATAL` | `InvalidGraphStructureException` |
| `EK-SEC-SES-001` | Fallo de integridad en la sesión. | `BLOCKER` | `SessionIntegrityException` |
| `EK-SEC-POL-001` | Edge prohibido por la política de seguridad. | `BLOCKER` | `ForbiddenEdgePolicyException` |
| `EK-SEC-POL-002` | Se excedió la profundidad máxima permitida. | `BLOCKER` | `MaxDepthExceededException` |
| `EK-SEC-POL-003` | Se excedió el límite de transiciones permitido. | `BLOCKER` | `TransitionRateLimitExceededException` |
| `EK-SEC-POL-004` | El tamaño de la sesión supera el límite permitido. | `BLOCKER` | `SessionStateSizeExceededException` |

### API, replay, versiones y sistema

| Código | Significado | Severidad | Tipos de excepción asociados |
| --- | --- | --- | --- |
| `EK-API-001` | Request inválida. | `BLOCKER` | `InvalidFlowIdException`, `MalformedRequestException` |
| `EK-API-002` | Falta un parámetro requerido. | `BLOCKER` | `MissingParameterException` |
| `EK-API-003` | No autorizado. | `BLOCKER` | `UnauthorizedException` |
| `EK-API-004` | Flow no encontrado. | `BLOCKER` | `FlowNotFoundException`, `MissingFlowException` |
| `EK-REPLAY-001` | Datos de sesión incompletos o inconsistentes para replay. | `BLOCKER` | `ReplayMissingSessionDataException` |
| `EK-REPLAY-002` | Versión de motor incompatible para replay. | `BLOCKER` | `ReplayIncompatibleEngineVersionException` |
| `EK-REPLAY-003` | Regla no determinista detectada durante replay. | `RULE_FAILURE` | `ReplayNonDeterministicRuleException` |
| `EK-VERSION-100` | Versión SDK/API incompatible. | `BLOCKER` | `SdkApiCompatibilityException` |
| `EK-SYS-001` | Error inesperado. | `FATAL` | `UnexpectedException` |
| `EK-SYS-002` | Fallo en dependencia externa. | `FATAL` | `DependencyFailureException` |
| `EK-SYS-003` | Error de serialización. | `FATAL` | `SerializationException` |

## Códigos adicionales y significados compartidos

Las etapas de validación pueden pasar un código a `GraphValidationException` en lugar de utilizar el general.

| Código | Significado en el productor |
| --- | --- |
| `EK-GRAPH-003` / `004` | La validación estructural también los utiliza para IDs de nodo/arista ausentes o inválidos. Mensaje y contexto los distinguen de duplicados. |
| `EK-GRAPH-010` | Referencia de extremo inválida/ausente o referencia de arista de condición incorrecta. |
| `EK-GRAPH-011` | Metadata/output huérfano o referencia de label incorrecta. |
| `EK-GRAPH-020` | Raíz terminal o nodo no terminal sin aristas salientes. |
| `EK-GRAPH-021` | Nodo terminal con aristas salientes. |
| `EK-GRAPH-030` | Representación incorrecta de extremos o relación estructural nodo/arista inválida. |
| `EK-GRAPH-031` | Self-loop directo. |
| `EK-GRAPH-032` | Conexión origen/destino duplicada. |
| `EK-GRAPH-040` | Condición/parámetros inválidos o conjunción contradictoria demostrada estáticamente. |
| `EK-GRAPH-041` | Handler personalizado inválido, fuera de allowlist o sin allowlist en validación estricta de custom_rule. |
| `EK-GRAPH-050` | Nodo inaccesible desde la raíz. |
| `EK-GRAPH-051` | Ausencia de terminal o de camino estructural hacia un terminal. |
| `EK-VALIDATION-001` | `TemporalValidationException`: datos u orden temporal inválidos. |

El límite del loader de arrays puede envolverlos como `EK-SEC-LOD-001` y conservar `validation_ek_code` en el contexto. El [esquema de grafos](https://docs.execkernel.org/es/reference/graph-schema/) explica los puntos de validación.

Otros constructores y parsers añaden estos códigos fuera del catálogo central:

| Código | Excepción o fuente | Significado y datos útiles |
| --- | --- | --- |
| `EK-PERF-004` | `HistoryLimitExceededException` | `history_type`, `entries`, `max_entries`; desbordamiento de historial rechazado. |
| `EK-PERSIST-003` | `SessionPersistenceTimeoutException` | `operation`, `duration_ms`, `max_ms`, `session_id`. |
| `EK-TIME-002` | `SessionExpiredException` | `session_start`, `session_age`, `session_ttl`, `reason`, `idle_age`, `idle_ttl`, `hard_expiration`. |
| `EK-INPUT-400` | `RequestInputException` del middleware core | Campos o declaraciones de petición inválidos; contexto según el llamante. |
| `EK-INT-999` | Conversión de errores del core | Fallo no perteneciente al dominio; mensaje público genérico y clase de excepción. |
| `EK-DSL-014` | `TimeDslException` | `reason=duplicate_clause`. |
| `EK-DSL-015` | `TimeDslException` | Fecha de referencia ausente o marcador `today` sin resolver. |
| `EK-DSL-016` | `TimeDslException` | Contenido restante tras el bloque temporal. |
| `EK-DSL-017` | `TimeDslException` | Bloque temporal vacío. |
| `EK-DSL-018` | `TimeDslException` | Expresión cron inválida. |
| `EK-DSL-019` | `TimeDslException` | Entero inválido. |

`EK-RULE-004` corresponde a dos constructores distintos: `BrokenConditionReferenceException` aporta `condition_id` y `edge_id`; `RuleEvaluationTimeoutException` aporta `duration_ms`, `max_ms`, `rule` y `edge_id` opcional. El código por sí solo no los distingue.

`EK-PERF-003` puede describir bytes de payload o entradas de contexto. `PayloadTooLargeException` aporta `size_bytes`, `max_bytes`, `payload_type` y `node_id`; `ContextLimitExceededException`, `entries`, `max_entries`, `estimated_bytes`, `payload_type` y `policy`.

## Contexto para las decisiones de aplicación

| Fallo | Campos que consultar | Contrato relacionado |
| --- | --- | --- |
| Clave de contexto inválida | `invalid_keys` | [Configuración y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/). |
| Estado inválido | `reason` y datos del campo afectado | [Serialización de estado](https://docs.execkernel.org/es/reference/session-state-serialization/). |
| Regla mal formada | `rule`, `field` y `reason`, cuando se aportan | [Parámetros de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/). |
| Navegación bloqueada | `ForbiddenEdgeException`: `edge_id`; `rule`, `reason`, `blocked_ek_code` y `details` opcionales | El código exterior es `EK-SEC-NAV-002`; el de la condición subyacente puede ser otro. |
| Conflicto de persistencia | `session_id`; `expected_hash` y `actual_hash` opcionales | [Concurrencia y revisiones](https://docs.execkernel.org/es/state/concurrency-revisions/). |
| Bloqueo no adquirido | `session_id`; `lock_key` y `ttl_seconds` opcionales | Estado del proveedor de bloqueo; reintentar después es una decisión de aplicación. |
| Fallo de integridad | `reason` y datos del productor | Comprueba representación persistida y configuración de claves antes de reutilizarla. |
| Fallo de replay | `reason`, `expected_version`/`actual_version` o `rule_type` | [Exportación de estado y replay](https://docs.execkernel.org/es/reference/state-export-replay/). |

Son campos diagnósticos disponibles, no un schema cerrado garantizado en cualquier error remoto. Un adaptador puede omitir intencionadamente el contexto del dominio.

## Correspondencias de la API independiente

La API independiente tiene un mapper explícito de excepciones. Su respuesta ordinaria mapeada es:

```json
{
  "error": {
    "code": "EK-SESSION-001",
    "message": "Session not found.",
    "details": {
      "http": 404,
      "trace_id": "request-ref-01"
    }
  }
}
```

El ejemplo representa una sesión ausente o caducada. La petición real aporta o recibe su identificador de traza. El mapper emite mensajes públicos fijos y no reenvía contexto arbitrario del core.

| Código observado en API | Estado HTTP | Condición mapeada |
| --- | --- | --- |
| `EK-INPUT-400`; `EK-API-001` para petición mal formada del dominio | 400 | JSON o campos de petición inválidos |
| `EK-SEC-CTX-001`, `EK-PERF-003`, `EK-META-003` | 400 | Clave de contexto inválida, límite de contexto o idioma desconocido |
| `EK-HTTP-404` | 404 | Ruta desconocida |
| `EK-API-004`, `EK-SELECT-002` | 404 | Grafo desconocido o nodo destino ausente |
| `EK-SESSION-001` | 404 | Sesión ausente (incluidas las caducadas que el almacén ya no devuelve) |
| `EK-TIME-002` | 410 | Caducidad de sesión detectada por el motor |
| `EK-SEC-NAV-001`, `EK-SELECT-001` | 400 | Arista o selección inválida |
| `EK-SEC-NAV-002`, `EK-RULE-003`, `EK-SEC-CON-001`, `EK-SEC-POL-001/002/004` | 403 | Arista bloqueada, rechazo de regla o política de seguridad |
| `EK-SEC-CYC-001`, `EK-CYCLE-001/002/003` | 409 | Arista reutilizada o ciclo |
| `EK-STATE-004/007`, `EK-RACE-001`, `EK-LOCK-001`, `EK-SEC-SES-001`, `EK-PERF-004` | 409 | Transición terminal, conflicto de persistencia o concurrencia, integridad o límite de historial |
| `EK-SEC-POL-003` | 429 | Límite de transiciones del motor |
| `EK-API-003` | 401 | Rechazo de bearer del despliegue |
| `EK-RATE-429` | 429 | Límite de peticiones |
| `EK-HTTP-405` | 405 | Método no permitido |
| `EK-ENGINE-500` | 500 | Fallo interno del motor/adaptador |
| `EK-ENGINE-500` | 503 | Bootstrap/backend no disponible |
| `EK-INPUT-400` | 413 | Límite de cuerpo de Nginx |

Nginx utiliza `EK-RATE-429` para los límites de peticiones en el ingreso, con sólo `http` y `trace_id` en los detalles del error. El motor devuelve `EK-SEC-POL-003` cuando su política opcional de frecuencia de transiciones rechaza una elección.

El mapper de la API conserva los códigos conocidos y seguros del dominio, con mensajes públicos fijos; nunca serializa el contexto de la excepción original. Los fallos internos o desconocidos devuelven un error genérico de servidor. El middleware HTTP del core tiene un envelope distinto y comparte la correspondencia de estados conocidos.

## Representaciones SDK y fallos de transporte

El SDK PHP utiliza el namespace `ExecKernel\Exceptions`, distinto de `ExecKernel\Exception` del core. Tanto el cliente local como el HTTP mapean el código EK original. Las familias `SESSION`, `STATE`, `CYCLE` y `SELECT`, además de `EK-SEC-NAV-001`, `EK-SEC-CYC-001`, `EK-TIME-002`, `EK-SEC-SES-001`, `EK-RACE-001` y `EK-LOCK-001`, se convierten en `ExecKernelInvalidStateException`. Los demás errores mapeados utilizan la clase neutral `ExecKernelExecutionException`. Por ejemplo, una sesión ausente es `EK-SESSION-001` en ambos clientes. Las respuestas HTTP aportan además estado y traza.

Los fallos de conexión y timeout utilizan `ExecKernelConnectionException` y `ExecKernelTimeoutException`. `details.retryable_transport` registra la elegibilidad del transporte; la mutabilidad de la operación y la `RetryPolicy` configurada siguen controlando si se repite la petición. Un throwable local inesperado se envuelve con `EK-SYS-001`. Un fallo genérico de transporte puede utilizar `EK-SYS-002` con reintento desactivado.

`ExecKernelError` de JavaScript expone `ekCode`, `type`, `context` y los campos opcionales `severity` e `hint`; `isCode(prefix)` comprueba un prefijo. `fromUnknown` admite alias de envelopes core/API y combina detalles con contexto, conservando metadatos HTTP/traza válidos. Los códigos inválidos o contradictorios utilizan `EK-EXTERNAL-000`.

| Fallo de transporte JavaScript | Resultado |
| --- | --- |
| Fetch rechaza la petición | `EK-EXTERNAL-000`, tipo `NetworkError`. |
| JSON inválido en respuesta HTTP correcta | `EK-SYS-003`. |
| JSON inválido con HTTP `300` o superior | `EK-EXTERNAL-000`. |

El SDK no deduce de esos nombres que un reintento sea siempre seguro. Las referencias [PHP](https://docs.execkernel.org/es/reference/php-sdk/) y [JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) y la [guía de diagnóstico](https://docs.execkernel.org/es/production/debugging-troubleshooting/) explican las fronteras de transporte y recuperación.

Los constructores de extensiones, el registro de plugins y los adaptadores aportados pueden propagar excepciones ordinarias o códigos definidos por el llamante. El catálogo no impone un código nuevo a cualquier fallo de aplicación.
