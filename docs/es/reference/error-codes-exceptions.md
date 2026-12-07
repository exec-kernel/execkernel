---
title: "Códigos de error y excepciones"
description: "Códigos de error del núcleo, contexto de excepciones, representaciones SDK y correspondencias HTTP explícitas de la API independiente."
---

Utiliza el código EK estable para identificar errores, no el texto del mensaje de diagnóstico. El núcleo utiliza `ekCode`/`ek_code`; la API independiente utiliza `error.code`; las representaciones SDK se especifican más abajo.

## Catálogo central

Los 87 códigos del catálogo, con un punto de partida para el diagnóstico. Algunos códigos tienen varios productores: inspecciona el contexto asociado y no deduzcas que un reintento es seguro solo por el código.

Descarga el [catálogo legible por máquina y el índice de excepciones](https://docs.execkernel.org/examples/reference/error-codes-exceptions.json) para obtener los mensajes predeterminados y nombres de clase exactos. Una entrada del catálogo no implica que haya una clase dedicada en cada adaptador.

### Validación e importación de grafos

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-VALID-001` | Fallo general de validación. **Comprueba:** Inspecciona el mensaje y el contexto de validación; valida la definición completa antes de cargarla. | `FATAL` | `EmptyGraphException`, `FlowConfigurationException`, `GraphValidationException`, `InvalidMetadataException`, `InvalidNodeTypeException` |
| `EK-VALID-002` | Estructura de grafo incoherente. **Comprueba:** Verifica las referencias de nodos y aristas, la accesibilidad de terminales y la estructura del grafo. | `FATAL` | `InconsistentGraphException` |
| `EK-VALID-003` | No se cumplen los requisitos de validación estricta. **Comprueba:** Corrige los diagnósticos del modo estricto en lugar de deshabilitar la validación. | `FATAL` | `StrictValidationException` |
| `EK-GRAPH-001` | Falta el nodo raíz. **Comprueba:** Declara una raíz existente que no sea terminal. | `FATAL` | `MissingRootError`, `MissingRootException` |
| `EK-GRAPH-002` | Varios nodos raíz. **Comprueba:** Mantén exactamente una declaración de raíz. | `FATAL` | `MultipleRootsException` |
| `EK-GRAPH-003` | Identificador de nodo duplicado. **Comprueba:** Verifica que los ID de nodo sean únicos y enteros válidos. | `FATAL` | `DuplicateNodeIdException` |
| `EK-GRAPH-004` | Identificador de arista duplicado. **Comprueba:** Verifica que los ID de arista sean únicos y enteros válidos. | `FATAL` | `DuplicateEdgeIdException` |
| `EK-GRAPH-005` | Conexión duplicada entre nodos. **Comprueba:** Elimina las conexiones duplicadas con el mismo origen y destino. | `FATAL` | `DuplicateEdgeException` |
| `EK-GRAPH-006` | La arista referencia un nodo ausente. **Comprueba:** Asegúrate de que ambos ID de extremo existan en la definición. | `FATAL` | `BrokenReferenceException` |
| `EK-GRAPH-007` | El nodo terminal tiene aristas salientes. **Comprueba:** Elimina las aristas salientes del nodo terminal o cambia su tipo. | `FATAL` | `TerminalNodeHasEdgesException` |
| `EK-GRAPH-008` | El nodo es inaccesible desde la raíz. **Comprueba:** Conecta el nodo indicado a un camino desde la raíz, o elimínalo. | `FATAL` | `UnreachableNodeException` |
| `EK-GRAPH-060` | Versión de grafo o DSL incompatible con el motor. **Comprueba:** Compara las declaraciones de revisión de grafo, DSL y sesión con la política de versiones configurada. | `FATAL` | `VersionCompatibilityException` |
| `EK-IMPORT-001` | El nodo del esquema carece de ID válido. **Comprueba:** Proporciona un ID entero válido para cada nodo. | `FATAL` | `ImporterMissingNodeIdException` |
| `EK-IMPORT-002` | La arista del esquema referencia un nodo ausente. **Comprueba:** Corrige los extremos de arista que referencian nodos ausentes. | `FATAL` | `ImporterBrokenEdgeReferenceException`, `UnknownNodeError` |
| `EK-IMPORT-003` | Tipo de regla de esquema no admitido. **Comprueba:** Verifica el nombre de regla de entrada y su forma de importación admitida o extensión registrada. | `FATAL` | `ImporterUnsupportedRuleException` |
| `EK-IMPORT-004` | Salida terminal del esquema no válida. **Comprueba:** Verifica los ID de terminal, los tipos de salida y los campos requeridos. | `FATAL` | `ImporterInvalidTerminalOutputException`, `InvalidTerminalError` |
| `EK-IMPORT-005` | Entrada de esquema JSON mal formada. **Comprueba:** Lee el motivo y el campo; corrige registros mal formados, representaciones mezcladas o alias contradictorios. | `FATAL` | `ImporterMalformedSchemaException` |

### Carga, presentación y salidas

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-META-001` | Metadatos duplicados para un nodo e idioma. **Comprueba:** Mantén un registro de metadatos por nodo e idioma. | `WARNING` | `DuplicateMetadataException` |
| `EK-META-002` | Etiqueta duplicada para una arista e idioma. **Comprueba:** Mantén una etiqueta por arista e idioma. | `WARNING` | `DuplicateLabelException` |
| `EK-META-003` | Idioma no reconocido. **Comprueba:** Verifica el idioma solicitado frente al grafo y la política de seguridad. | `WARNING` | `UnknownLanguageException` |
| `EK-META-004` | Metadatos o etiqueta requeridos no disponibles. **Comprueba:** Proporciona el título o la etiqueta requeridos para el idioma predeterminado. | `WARNING` | `MissingLabelException`, `MissingMetadataException`, `NodeMetadataMissingException` |
| `EK-WARN-033` | Elemento de importación o exportación obsoleto. **Comprueba:** Lee la advertencia y sustituye el elemento obsoleto o corrige la declaración de compatibilidad. | `WARNING` | Entrada del catálogo |
| `EK-OUTPUT-001` | Salidas asociadas a un nodo no terminal. **Comprueba:** Asocia las salidas únicamente a nodos terminales. | `FATAL` | `NonTerminalOutputException` |
| `EK-OUTPUT-002` | Salida no válida o ausente. **Comprueba:** Verifica el tipo de salida, el contenido o URL requeridos y el resultado del validador. | `FATAL` | `InvalidOutputException`, `InvalidOutputFormatException`, `MissingOutputException` |
| `EK-LOADER-001` | Entrada de ArrayGraphLoader no válida. **Comprueba:** Verifica que el cargador reciba la representación de array requerida. | `FATAL` | `LoaderInvalidArrayException` |
| `EK-LOADER-002` | Fallo de consulta del cargador SQL. **Comprueba:** Verifica la conexión PDO, el error de consulta y la configuración del repositorio. | `FATAL` | `SqlLoaderQueryException` |
| `EK-LOADER-003` | Esquema SQL incorrecto o incompatible. **Comprueba:** Compara el esquema SQL real con las tablas de grafo requeridas. | `FATAL` | `BrokenSqlSchemaException` |
| `EK-LOADER-004` | Fallo del importador o del análisis DSL. **Comprueba:** Inspecciona el formato, motivo y línea/columna cuando estén disponibles; corrige la entrada JSON o DSL. | `FATAL` | `ImporterParseException`, `MermaidSyntaxError` |

### Reglas y sintaxis temporal

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-RULE-001` | Tipo de regla desconocido. **Comprueba:** Utiliza un nombre de regla registrado en el evaluador, no un alias exclusivo de importación. | `RULE_FAILURE` | `UnknownRuleTypeException` |
| `EK-RULE-002` | Regla mal formada. **Comprueba:** Verifica la regla, campo y motivo indicados frente a su contrato de parámetros. | `RULE_FAILURE` | `InvalidRuleFormatException` |
| `EK-RULE-003` | No se cumplen las condiciones de la arista. **Comprueba:** Inspecciona los resultados de condición y el contexto/historial actual; selecciona una alternativa disponible. | `BLOCKER` | `ConditionEvaluationException`, `EdgeConditionBlockedException` |
| `EK-RULE-004` | La condición referencia una arista ausente; también se utiliza cuando se supera el timeout de evaluación de regla. **Comprueba:** Distingue una referencia de arista ausente de un exceso de tiempo transcurrido mediante el contexto de excepción. | `RULE_FAILURE` | `BrokenConditionReferenceException`, `RuleEvaluationTimeoutException` |
| `EK-RULE-006` | El circuit breaker de reglas está abierto. **Comprueba:** Inspecciona los fallos repetidos del handler y su política de recuperación de circuito; corrige el handler que falla. | `RULE_FAILURE` | `RuleCircuitOpenException` |
| `EK-RULE-021` | Fallo de ejecución del sandbox. **Comprueba:** Inspecciona el fallo del sandbox y la configuración del driver; corrige el handler o el entorno de ejecución. | `RULE_FAILURE` | `SandboxRuntimeException` |
| `EK-RULE-022` | Valor de retorno del sandbox no válido. **Comprueba:** Haz que el handler devuelva el resultado booleano requerido. | `RULE_FAILURE` | `SandboxInvalidReturnException` |
| `EK-FATAL-003` | Sandbox no disponible. **Comprueba:** Configura un driver de sandbox admitido antes de ejecutar handlers personalizados. | `FATAL` | `SandboxDriverUnavailableException` |
| `EK-DSL-001` | Sintaxis TimeDSL no válida. **Comprueba:** Lee el motivo del parser y corrige la sintaxis de la cláusula temporal. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-002` | Cabecera de bloque TimeDSL no válida. **Comprueba:** Utiliza una cabecera de bloque temporal válida para la arista prevista. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-003` | Bloque TimeDSL sin cerrar. **Comprueba:** Cierra el bloque temporal con el delimitador requerido. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-004` | Cron mezclado con reglas de ventana temporal. **Comprueba:** Utiliza cron por separado de las cláusulas de ventana temporal incompatibles. | `RULE_FAILURE` | Entrada del catálogo |
| `EK-DSL-005` | Reglas adicionales asociadas a cron. **Comprueba:** Elimina las reglas adicionales incompatibles de la declaración cron. | `RULE_FAILURE` | Entrada del catálogo |
| `EK-DSL-006` | Intervalo de fechas TimeDSL no válido. **Comprueba:** Verifica las fechas de calendario y el orden de los límites. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-007` | Intervalo horario TimeDSL no válido. **Comprueba:** Verifica la sintaxis del literal horario y la forma de intervalo admitida. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-008` | Día de semana TimeDSL no válido. **Comprueba:** Utiliza abreviaturas de día de semana admitidas. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-009` | Intervalo de edad de sesión TimeDSL no válido. **Comprueba:** Utiliza límites de segundos enteros no negativos en el orden correcto. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-010` | Expresión TimeDSL desconocida. **Comprueba:** Utiliza una cláusula TimeDSL admitida. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-011` | Fecha TimeDSL no válida. **Comprueba:** Corrige el literal de fecha y el valor de calendario. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-012` | Hora TimeDSL no válida. **Comprueba:** Corrige el literal horario y el valor del reloj. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-013` | Arista TimeDSL desconocida. **Comprueba:** Verifica que exista la arista referenciada. | `RULE_FAILURE` | `TimeDslException` |

### Navegación, sesiones y persistencia

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-CYCLE-002` | Bucle directo sobre sí mismo. **Comprueba:** Elimina la arista que conecta un nodo consigo mismo. | `BLOCKER` | `DirectCycleException` |
| `EK-CYCLE-003` | Riesgo de bucle infinito. **Comprueba:** Revisa el patrón del grafo y asegúrate de que exista una ruta utilizable hacia un terminal. | `BLOCKER` | `InfiniteLoopRiskException` |
| `EK-SELECT-001` | Selección de arista no válida para el estado actual. **Comprueba:** Actualiza el payload de sesión actual y selecciona una arista saliente existente. | `BLOCKER` | `EdgeNotAllowedException`, `EdgeNotFoundException`, `InvalidEdgeSelectionException` |
| `EK-SELECT-002` | Nodo de destino no válido. **Comprueba:** Verifica el nodo de destino frente a la revisión de grafo utilizada por la sesión. | `BLOCKER` | `InvalidNodeSelectionException`, `NodeNotFoundException` |
| `EK-SELECT-003` | No se ha seleccionado arista. **Comprueba:** Proporciona el ID de la arista seleccionada. | `BLOCKER` | `MissingSelectionException` |
| `EK-CYCLE-001` | Arista ya utilizada en esta sesión. **Comprueba:** Inspecciona el historial de aristas utilizadas y elige otra arista disponible; no borres el historial. | `BLOCKER` | `EdgeReuseException` |
| `EK-SESSION-001` | Sesión no encontrada. **Comprueba:** Verifica el ID de sesión, entorno y caducidad/eliminación del almacén; inicia otra sesión solo cuando corresponda. | `BLOCKER` | `SessionNotFoundException` |
| `EK-SESSION-002` | Estado de sesión no válido o corrupto. **Comprueba:** Inspecciona el motivo del estado, identidad, nodo, historial y timestamps antes de reconstruirlo. | `FATAL` | `InvalidSessionStateException`, `SessionStateCorruptedException` |
| `EK-SESSION-003` | Clave de contexto no disponible. **Comprueba:** Proporciona el valor de contexto validado requerido o gestiona su ausencia. | `BLOCKER` | `ContextAccessException`, `ContextKeyMissingException` |
| `EK-STATE-004` | No se puede continuar desde un nodo terminal. **Comprueba:** Devuelve el resultado terminal en lugar de elegir otra arista. | `BLOCKER` | `TerminalNodeTransitionException` |
| `EK-STATE-007` | Conflicto de persistencia de sesión. **Comprueba:** Recarga la sesión confirmada después del conflicto de escritura antes de decidir si repites la elección. | `BLOCKER` | `SessionPersistenceConflictException` |
| `EK-LOCK-001` | No se pudo adquirir el bloqueo de sesión. **Comprueba:** Inspecciona la propiedad del bloqueo y disponibilidad del proveedor; recupera la sesión confirmada antes de reintentar. | `BLOCKER` | `SessionLockNotAcquiredException` |
| `EK-RACE-001` | Navegación concurrente detectada. **Comprueba:** Carga el último estado y resuelve las peticiones en competencia antes de seleccionar de nuevo. | `BLOCKER` | `ConcurrentNavigationException` |

### Seguridad y rendimiento

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-PERF-001` | Se ha superado la duración de operación o navegación del motor. **Comprueba:** Inspecciona la duración medida y el presupuesto de navegación/operación configurado; investiga el trabajo lento. | `BLOCKER` | `NavigationTimeExceededException`, `NodeExecutionTimeExceededException` |
| `EK-PERF-002` | Se ha superado la duración de regla personalizada. **Comprueba:** Inspecciona la duración de la regla personalizada y el presupuesto configurado; optimízala o configúrala adecuadamente. | `BLOCKER` | `UserRuleTooSlowException` |
| `EK-PERF-003` | Se ha superado el límite de tamaño de payload o entradas de contexto. **Comprueba:** Inspecciona el tipo de payload, tamaño/entradas y límite; reduce los datos innecesarios de payload o contexto. | `BLOCKER` | `ContextLimitExceededException`, `PayloadTooLargeException` |
| `EK-SEC-NAV-001` | Arista no válida para el nodo actual. **Comprueba:** Verifica la arista seleccionada frente al nodo y grafo actuales. | `BLOCKER` | `InvalidEdgeException` |
| `EK-SEC-NAV-002` | Arista bloqueada por sus condiciones. **Comprueba:** Inspecciona la regla, motivo y código de error subyacente; distingue condiciones falsas de fallos de ejecución. | `BLOCKER` | `ForbiddenEdgeException` |
| `EK-SEC-CYC-001` | Arista repetida en la sesión. **Comprueba:** Verifica el historial de aristas utilizadas y selecciona una alternativa disponible sin restablecer el historial. | `BLOCKER` | `CycleBreakerViolationException` |
| `EK-SEC-CON-001` | Regla no válida o fallida. **Comprueba:** Inspecciona la regla fallida y el error de evaluación subyacente; corrige la regla o sus entradas. | `RULE_FAILURE` | `RuleFailureException` |
| `EK-SEC-CTX-001` | Clave de contexto no válida o prohibida. **Comprueba:** Verifica las claves no válidas frente a los nombres reservados, la lista de permitidos y la política de expresiones regulares. | `BLOCKER` | `InvalidContextKeyException` |
| `EK-SEC-LOD-001` | Estructura de grafo no válida o corrupta. **Comprueba:** Inspecciona el código de validación subyacente y corrige el grafo antes de cargarlo. | `FATAL` | `InvalidGraphStructureException` |
| `EK-SEC-SES-001` | Fallo de integridad de sesión. **Comprueba:** Verifica el emparejamiento de estado y firma, ID de sesión y configuración de la clave de integridad antes de reutilizarlos. | `BLOCKER` | `SessionIntegrityException` |
| `EK-SEC-POL-001` | Arista prohibida por la política de seguridad. **Comprueba:** Verifica si la arista solicitada está permitida por la política de aplicación. | `BLOCKER` | `ForbiddenEdgePolicyException` |
| `EK-SEC-POL-002` | Se ha superado la profundidad máxima del recorrido. **Comprueba:** Inspecciona la profundidad actual y el máximo configurado; utiliza una ruta permitida adecuada. | `BLOCKER` | `MaxDepthExceededException` |
| `EK-SEC-POL-003` | Se ha superado el límite de frecuencia de transiciones. **Comprueba:** Respeta el límite de frecuencia configurado antes de otra elección. | `BLOCKER` | `TransitionRateLimitExceededException` |
| `EK-SEC-POL-004` | Se ha superado el límite de tamaño del estado de sesión. **Comprueba:** Inspecciona el límite configurado y reduce los datos innecesarios de estado. | `BLOCKER` | `SessionStateSizeExceededException` |

### API, replay, versiones y sistema

| Código | Significado y qué comprobar | Severidad | Tipos de excepción |
| --- | --- | --- | --- |
| `EK-API-001` | Petición no válida. **Comprueba:** Verifica la estructura de petición, tipos de campo y selectores de identidad de la superficie HTTP utilizada. | `BLOCKER` | `InvalidFlowIdException`, `MalformedRequestException` |
| `EK-API-002` | Falta un parámetro requerido. **Comprueba:** Proporciona el campo requerido ausente. | `BLOCKER` | `MissingParameterException` |
| `EK-API-003` | Petición no autorizada. **Comprueba:** Verifica la política de acceso y las credenciales configuradas; no expongas secretos. | `BLOCKER` | `UnauthorizedException` |
| `EK-API-004` | Flujo no encontrado. **Comprueba:** Verifica la identidad del grafo y el catálogo configurado. | `BLOCKER` | `FlowNotFoundException`, `MissingFlowException` |
| `EK-REPLAY-001` | Datos de sesión incompletos o incoherentes para replay. **Comprueba:** Verifica la evidencia completa, identidad, selectores de ventana y requisito de ausencia de efectos. | `BLOCKER` | `ReplayMissingSessionDataException` |
| `EK-REPLAY-002` | Versión del motor de replay incompatible. **Comprueba:** Compara las versiones de compatibilidad del motor registradas y solicitadas. | `BLOCKER` | `ReplayIncompatibleEngineVersionException` |
| `EK-REPLAY-003` | Regla no determinista encontrada durante replay. **Comprueba:** Utiliza una regla determinista admitida para reevaluación o reconstrucción estricta de evidencia registrada. | `RULE_FAILURE` | `ReplayNonDeterministicRuleException` |
| `EK-VERSION-100` | Declaración SDK/API incompatible. **Comprueba:** Verifica ambas versiones SDK/API declaradas frente a la matriz de políticas admitida. | `BLOCKER` | `SdkApiCompatibilityException` |
| `EK-SYS-001` | Error inesperado. **Comprueba:** Utiliza el ID de traza y los logs de diagnóstico para investigar; no supongas que una escritura incierta ha fallado. | `FATAL` | `UnexpectedException` |
| `EK-SYS-002` | Fallo de dependencia externa. **Comprueba:** Verifica la dependencia que falla y reconcilia cualquier persistencia no confirmada antes de reintentar. | `FATAL` | `DependencyFailureException` |
| `EK-SYS-003` | Fallo de serialización. **Comprueba:** Verifica los datos serializados, codificación y estructura de respuesta esperada. | `FATAL` | `SerializationException` |

## Códigos de productores adicionales y significados coincidentes

Las etapas de validación pueden proporcionar un código a `GraphValidationException` en lugar de utilizar su valor general predeterminado.

| Código | Significado en el productor |
| --- | --- |
| `EK-GRAPH-003` / `004` | La validación estructural también utiliza estos códigos para ID de nodo o arista ausentes o no válidos. Lee el mensaje y el contexto para distinguirlos de los duplicados. |
| `EK-GRAPH-010` | Referencia de extremo no válida o ausente, o referencia de arista de condición no válida. |
| `EK-GRAPH-011` | Metadatos o salida huérfanos, o referencia de etiqueta no válida. |
| `EK-GRAPH-020` | Raíz terminal o nodo no terminal sin aristas salientes. |
| `EK-GRAPH-021` | Nodo terminal con aristas salientes. |
| `EK-GRAPH-030` | Representación de extremo o relación estructural de nodo/arista no válida. |
| `EK-GRAPH-031` | Bucle directo sobre sí mismo. |
| `EK-GRAPH-032` | Conexión de origen/destino duplicada. |
| `EK-GRAPH-040` | Condición o parámetros no válidos, o conjunción contradictoria demostrada estáticamente. |
| `EK-GRAPH-041` | Handler personalizado no válido, fuera de la lista de permitidos o lista ausente en la validación estricta de reglas personalizadas. |
| `EK-GRAPH-050` | Nodo inaccesible desde la raíz. |
| `EK-GRAPH-051` | Sin terminal o sin camino estructural a un terminal. |
| `EK-VALIDATION-001` | `TemporalValidationException`: datos temporales u orden no válidos. |

El límite de un cargador de arrays puede envolver estos errores como `EK-SEC-LOD-001` conservando `validation_ek_code` en el contexto. El [esquema de grafo](https://docs.execkernel.org/es/reference/graph-schema/) explica los puntos de entrada de validación.

Otros constructores y parsers añaden estos códigos fuera del catálogo central:

| Código | Excepción u origen | Significado y datos útiles |
| --- | --- | --- |
| `EK-PERF-004` | `HistoryLimitExceededException` | `history_type`, `entries`, `max_entries`; desbordamiento de historial rechazado. |
| `EK-PERSIST-003` | `SessionPersistenceTimeoutException` | `operation`, `duration_ms`, `max_ms`, `session_id`. |
| `EK-TIME-002` | `SessionExpiredException` | `session_start`, `session_age`, `session_ttl`, `reason`, `idle_age`, `idle_ttl`, `hard_expiration`. |
| `EK-INPUT-400` | `RequestInputException` del middleware del núcleo | Campos de petición no válidos o declaraciones contradictorias; el contexto depende de quien llama. |
| `EK-INT-999` | Conversión de errores del núcleo | Fallo ajeno al dominio no gestionado; mensaje público genérico y clase de excepción. |
| `EK-DSL-014` | `TimeDslException` | `reason=duplicate_clause`. |
| `EK-DSL-015` | `TimeDslException` | Falta la fecha de referencia o marcador `today` sin resolver. |
| `EK-DSL-016` | `TimeDslException` | Entrada sobrante después de un bloque temporal. |
| `EK-DSL-017` | `TimeDslException` | Bloque temporal vacío. |
| `EK-DSL-018` | `TimeDslException` | Expresión cron no válida. |
| `EK-DSL-019` | `TimeDslException` | Entero no válido. |

`EK-RULE-004` tiene dos constructores distintos: `BrokenConditionReferenceException` contiene `condition_id` y `edge_id`; `RuleEvaluationTimeoutException` contiene `duration_ms`, `max_ms`, `rule` y `edge_id` opcional. El código por sí solo no permite distinguirlos.

`EK-PERF-003` puede describir bytes de payload o entradas de contexto. `PayloadTooLargeException` proporciona `size_bytes`, `max_bytes`, `payload_type` y `node_id`; `ContextLimitExceededException` proporciona `entries`, `max_entries`, `estimated_bytes`, `payload_type` y `policy`.

## Contexto utilizado para decisiones de aplicación

| Fallo | Campos que inspeccionar | Contrato relevante |
| --- | --- | --- |
| Clave de contexto no válida | `invalid_keys` | [Configuración y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/). |
| Estado no válido | `reason` y datos específicos del campo | [Serialización de estado](https://docs.execkernel.org/es/reference/session-state-serialization/). |
| Regla mal formada | `rule`, `field`, `reason` cuando se proporcionan | [Parámetros de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/). |
| Navegación bloqueada | `ForbiddenEdgeException`: `edge_id`; `rule`, `reason`, `blocked_ek_code` y `details` opcionales | El código externo es `EK-SEC-NAV-002`; el código de condición subyacente puede ser distinto. |
| Conflicto de persistencia | `session_id`; `expected_hash` y `actual_hash` opcionales | [Concurrencia y revisiones](https://docs.execkernel.org/es/guides/concurrency/). |
| Bloqueo no disponible | `session_id`; `lock_key` y `ttl_seconds` opcionales | Estado del proveedor de bloqueo; un reintento posterior es una decisión de aplicación. |
| Fallo de integridad | `reason` y datos proporcionados por el productor | Verifica la representación persistida y la configuración de clave antes de reutilizarlas. |
| Fallo de replay | `reason`, `expected_version`/`actual_version` o `rule_type` | [Exportación de estado y replay](https://docs.execkernel.org/es/reference/state-export-replay/). |

Estos son campos de diagnóstico disponibles, no un esquema cerrado garantizado en cada error transmitido. Un adaptador remoto puede omitir intencionadamente el contexto de dominio.

## Campos de excepción del núcleo y conversión

Las excepciones del núcleo derivan de `ExecKernel\Exception\ExecKernelException`.

| Miembro | Contrato |
| --- | --- |
| `ekCode: string` | Identificador ExecKernel de solo lectura como `EK-STATE-007`. |
| `getMessage(): string` | Explicación proporcionada por el productor; no la analices como identificador estable. |
| `context: array` | Datos asociados de solo lectura. Los campos dependen de la excepción y del lugar de llamada. |
| `severity: string` | Severidad de solo lectura; valor explícito, valor predeterminado del catálogo o respaldo por familia. |
| `hint: ?string` | Sugerencia de recuperación opcional de solo lectura. |
| `httpStatus(): int` / `getCode()` | Estado entero de la excepción, por defecto `400` salvo sobrescritura. No es `ekCode` y no dicta la correspondencia HTTP de cada adaptador. |

Severidad: `INFO`, `WARNING`, `RULE_FAILURE`, `BLOCKER`, `FATAL`. No es una política universal de estado HTTP, reintento ni salida de proceso.

`ExecKernel::toErrorResponse` convierte una excepción del núcleo en `{"error": …}` con `ek_code`, `message`, `severity`, `context`, `hint` y `timestamp` Unix. También emite observaciones de error. Por ejemplo, un `SessionNotFoundException('session-ref')` convertido en el timestamp `1700000000` produce:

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

Conversión de Throwable ajeno al dominio: `EK-INT-999`, FATAL, clase de excepción en el contexto, mensaje genérico.

`ExceptionFactory::fromCode(string $code, array $context = []): ExecKernelException` y `fromArray(array $data): ExecKernelException` reconstruyen errores. Solo se utiliza una excepción concreta cuando puede conservar fielmente el código, mensaje, metadatos y contexto proporcionados; de lo contrario, el resultado es `GenericExecKernelException`. Los alias de código `ek_code`, `ekCode` y `code` deben coincidir cuando están presentes en un envoltorio transmitido. Los códigos transmitidos no válidos o contradictorios recurren a `EK-SYS-001` en este factory.

Las excepciones PHP ordinarias `InvalidArgumentException`, `TypeError`, `ValueError` no son automáticamente errores de dominio.

## Correspondencias de la API independiente

La API independiente tiene un mapper explícito de excepciones. Su respuesta ordinaria con correspondencia es:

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

Ejemplo de sesión ausente (404); la caducidad explícita del motor es 410. El ID de traza correlaciona la petición. El mapper utiliza mensajes públicos fijos y omite el contexto arbitrario del núcleo.

| Código API observado | Estado HTTP | Condición asignada |
| --- | --- | --- |
| `EK-INPUT-400`; `EK-API-001` para petición mal formada de dominio | 400 | JSON o campos de petición no válidos |
| `EK-SEC-CTX-001`, `EK-PERF-003`, `EK-META-003` | 400 | Clave de contexto no válida, límite de contexto o idioma desconocido |
| `EK-HTTP-404` | 404 | Ruta desconocida |
| `EK-API-004`, `EK-SELECT-002` | 404 | Grafo desconocido o nodo de destino ausente |
| `EK-SESSION-001` | 404 | Sesión ausente (incluidas las entradas caducadas que ya no devuelve el almacén) |
| `EK-TIME-002` | 410 | Caducidad explícita de sesión en el motor |
| `EK-SEC-NAV-001`, `EK-SELECT-001` | 400 | Arista o selección no válida |
| `EK-SEC-NAV-002`, `EK-RULE-003`, `EK-SEC-CON-001`, `EK-SEC-POL-001/002/004` | 403 | Arista bloqueada, rechazo de regla o política de seguridad |
| `EK-SEC-CYC-001`, `EK-CYCLE-001/002/003` | 409 | Arista reutilizada o ciclo |
| `EK-STATE-004/007`, `EK-RACE-001`, `EK-LOCK-001`, `EK-SEC-SES-001`, `EK-PERF-004` | 409 | Transición terminal, conflicto de persistencia o concurrencia, integridad o límite de historial |
| `EK-SEC-POL-003` | 429 | Límite de transiciones del motor |
| `EK-API-003` | 401 | Rechazo de bearer del despliegue |
| `EK-RATE-429` | 429 | Límite de tasa de peticiones |
| `EK-HTTP-405` | 405 | Método no permitido |
| `EK-ENGINE-500` | 500 | Fallo no gestionado del motor o adaptador |
| `EK-ENGINE-500` | 503 | Bootstrap o backend de despliegue no disponible |
| `EK-INPUT-400` | 413 | Límite de cuerpo de petición de Nginx |

Nginx utiliza `EK-RATE-429` para los límites de peticiones en el punto de entrada, con solo `http` y `trace_id` en los detalles del error. El motor devuelve `EK-SEC-POL-003` cuando su política opcional de frecuencia de transiciones rechaza una elección.

Los códigos seguros conocidos utilizan mensajes públicos fijos; los errores desconocidos o internos son genéricos. El HTTP del núcleo tiene su propio envoltorio con una correspondencia compartida de estados conocidos.

## Representaciones SDK y fallos de transporte

El SDK PHP utiliza el namespace `ExecKernel\Exceptions`, distinto de `ExecKernel\Exception` en el núcleo. Tanto el cliente local como el HTTP asignan el código EK original. Las familias `SESSION`, `STATE`, `CYCLE` y `SELECT`, más `EK-SEC-NAV-001`, `EK-SEC-CYC-001`, `EK-TIME-002`, `EK-SEC-SES-001`, `EK-RACE-001` y `EK-LOCK-001`, se asignan a `ExecKernelInvalidStateException`. Los demás errores asignados utilizan la excepción neutra `ExecKernelExecutionException`. Por ejemplo, una sesión ausente es `EK-SESSION-001` en cualquiera de los clientes. Las respuestas HTTP incluyen además metadatos de estado y traza.

Los fallos de conexión y timeout utilizan `ExecKernelConnectionException` y `ExecKernelTimeoutException`. La posibilidad de reintentar en el transporte queda registrada por `details.retryable_transport`; la mutabilidad de la operación y la `RetryPolicy` configurada siguen controlando si se repite una petición. Un throwable local inesperado genérico se envuelve con `EK-SYS-001`. Un fallo de transporte genérico puede utilizar `EK-SYS-002` con reintento deshabilitado.

`ExecKernelError` de JavaScript expone `ekCode`, `type`, `context`, `severity` opcional y `hint`; `isCode(prefix)` realiza una comprobación de prefijo. `fromUnknown` admite alias de envoltorio del núcleo y API, y fusiona detalles de diagnóstico con contexto, conservando metadatos HTTP y de traza válidos. Los códigos no válidos o contradictorios utilizan `EK-EXTERNAL-000`.

| Fallo de transporte JavaScript | Resultado |
| --- | --- |
| Fetch rechaza la petición | `EK-EXTERNAL-000`, tipo `NetworkError`. |
| JSON no válido en una respuesta HTTP satisfactoria | `EK-SYS-003`. |
| JSON no válido en HTTP `300` o superior | `EK-EXTERNAL-000`. |

La posibilidad de reintentar es específica del transporte y de la operación. Consulta [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/), [SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) y [Errores y recuperación](https://docs.execkernel.org/es/guides/errors/).

Las extensiones pueden propagar excepciones ordinarias o códigos definidos por quien llama; no se impone un código universal del catálogo.
