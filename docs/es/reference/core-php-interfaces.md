---
title: "Interfaces PHP y tipos públicos del core"
description: "Contratos de construcción, grafos, ejecución y persistencia para aplicaciones que integran el core PHP."
---

El core PHP ejecuta un `Graph` cargado sobre un `SessionState` y devuelve el estado y el payload que utiliza tu aplicación. Esta referencia agrupa sus puntos de entrada y tipos de valor alrededor de esa relación. La [guía de integración](https://docs.execkernel.org/es/integration/engine-factory-facade/) desarrolla su composición; el [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/) ofrece una interfaz de cliente distinta.

## Puntos de entrada y namespaces

| Tipo | Namespace | Responsabilidad de tu aplicación |
| --- | --- | --- |
| `ExecKernelFactory` | `ExecKernel\Infrastructure\Engine` | Aportar adaptadores y políticas opcionales y llamar a `build()`. |
| `ExecKernel`, `EngineResult` | `ExecKernel\Domain\Engine` | Aportar el grafo, las entradas de la operación y el estado; consumir el resultado. |
| `ExecKernelFacade` | `ExecKernel\Application` | Aportar motor y loader; utilizar identificadores de grafo con `start`, `next` y `resume`. |
| `GraphLoaderInterface` y tipos de grafo | `ExecKernel\Domain\Graph` | Cargar o construir el grafo antes de ejecutarlo. |
| `Context`, `History`, `SessionState` | `ExecKernel\Domain\Session` | Transportar datos de aplicación, historial y posición actual. |
| `SessionStoreInterface` y resultados de persistencia | `ExecKernel\SessionStore` | Guardar, recuperar y eliminar estado mediante un store. |

El constructor del motor no recibe un store. Un `EngineResult` es el resultado calculado; tu aplicación o un adaptador coordina la persistencia y la publicación de eventos.

## Construcción del motor

`ExecKernelFactory::build(): ExecKernel` no tiene argumentos obligatorios. Todos los parámetros siguientes admiten `null` como valor por defecto salvo `customRules`, cuyo valor es `[]`. Los argumentos con nombre permiten ver qué dependencias eliges:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Domain\Session\SessionExpirationPolicy;

$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(ttl: 3600),
);
```

Esto establece la política de caducidad del core. No configura el tiempo de retención de una base de datos ni el despliegue HTTP.

| Parámetro | Tipo admitido | Finalidad |
| --- | --- | --- |
| `customRules` | `array<string, string>` | Nombres de reglas personalizadas asociados a identificadores de handlers. |
| `eventBridge` | `EventBridgeInterface` | Puente de eventos externo. |
| `pluginRegistry` | `PluginRegistry` | Reglas y hooks de salida registrados. |
| `timeProvider` | `TimeProvider` | Tiempo de evaluación si la operación omite el timestamp. |
| `dateTimeEvaluator` | `DateTimeEvaluator` | Evaluación de condiciones temporales. |
| `stopwatch` | `StopwatchInterface` | Medición de duración. |
| `sessionTtlSeconds` | `int` | TTL utilizado si no se aporta una política de caducidad. |
| `sessionExpirationPolicy` | `SessionExpirationPolicy` | TTL, TTL de inactividad y caducidad absoluta. |
| `debugPayloadBuilder` | `DebugPayloadBuilder` | Payload detallado al solicitar `debug: true`. |
| `logger` | `LoggerAdapterInterface` | Logging del runtime. |
| `traceEmitter` | `TraceAdapterInterface` | Trazas del runtime. |
| `errorTelemetryEmitter` | `ErrorTelemetryEmitterInterface` | Telemetría de errores. |
| `auditLogger` | `AuditLoggerInterface` | Registros de auditoría. |
| `metricsCollector` | `MetricsAdapterInterface` | Métricas del runtime. |
| `sessionLock` | `SessionLockInterface` | Bloqueo de sesión en las operaciones que lo adquieren. |
| `stateVersioning` | `StateVersioningInterface` | Cálculo y comprobación del hash del estado. |
| `historyOverflowPolicy` | `HistoryOverflowPolicy` | Tratamiento del desbordamiento del historial. |
| `sandboxDriver` | `SandboxDriverInterface` | Ejecución de handlers personalizados. |
| `sessionIntegrity` | `SessionIntegrityInterface` | Firma y comprobación de integridad del estado. |
| `securityPolicy` | `FlowSecurityPolicy` | Restricciones de idioma, transición y estado. |
| `payloadSanitizer` | `PayloadSanitizerInterface` | Saneado de los campos de presentación admitidos. |
| `versionUpgradePolicy` | `SessionVersionUpgradePolicyInterface` | Decisión ante versiones distintas de grafo y sesión. |

Los tipos de motor y tiempo están en `Domain\Engine`; los de sesión, en `Domain\Session`; los de seguridad, en `Domain\Security`; los adaptadores de observabilidad, en `Observability`; y la interfaz de actualización, en `Domain\Versioning`, todos bajo `ExecKernel\`. [Configuración, valores por defecto y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/) especifica qué implementación o política se utiliza al omitir cada dependencia.

La construcción directa exige `Navigator`, `PayloadBuilder` y `FlowEventsDispatcher`. El navegador, su evaluador y su detector de ciclos, y el motor deben compartir el mismo dispatcher; una composición incoherente lanza `InvalidArgumentException`. La fábrica resuelve esa composición cuando tu aplicación no necesita hacerla explícitamente.

## Firmas de ejecución

Estas firmas pertenecen a `ExecKernel\Domain\Engine\ExecKernel`. `Graph`, `Context` y `SessionState` corresponden a los namespaces anteriores.

```php
start(
    Graph $graph, string $lang, ?Context $context = null,
    bool $debug = false, ?string $sessionId = null, ?int $timestamp = null,
    bool $deferEvents = false, ?string $operationId = null,
): EngineResult

choose(
    Graph $graph, SessionState $state, int $edgeId, string $lang,
    ?Context $contextUpdates = null, bool $debug = false,
    ?string $sessionId = null, ?int $timestamp = null,
    ?string $expectedStateHash = null, bool $deferEvents = false,
    ?string $operationId = null,
): EngineResult

resume(
    Graph $graph, SessionState $state, string $lang, bool $debug = false,
    ?string $sessionId = null, ?int $timestamp = null,
    bool $deferEvents = false, ?string $operationId = null,
): EngineResult

getPayload(
    Graph $graph, SessionState $state, string $lang, bool $debug = false,
    ?int $timestamp = null, ?Context $contextUpdates = null,
    ?string $operationId = null,
): array
```

| Operación | Estado y resultado |
| --- | --- |
| `start` | Comienza en `graph.rootNodeId`. Crea contexto e historial y devuelve el payload actual. |
| `choose` | Aplica una actualización candidata del contexto y valida la arista elegida antes de devolver el siguiente estado y payload. El estado de entrada sigue siendo el valor anterior del llamante. |
| `resume` | Comprueba compatibilidad entre grafo y sesión y caducidad; devuelve el estado actual y un payload regenerado sin elegir una arista. Una política de actualización puede resolver un grafo que corresponda a la revisión de la sesión; cambiar el estado serializado se rechaza con `EK-GRAPH-060` y el motivo `revision_change_requires_confirmed_transition`. |
| `getPayload` | Construye una previsualización con el estado y el contexto candidato opcional. Devuelve únicamente el payload: las actualizaciones candidatas no se entregan como estado de reemplazo. Publica los eventos recogidos. |

`timestamp` expresa tiempo Unix en segundos. Un valor explícito tiene prioridad sobre el reloj configurado. `sessionId` aporta correlación y, donde se utiliza, contexto para bloqueo e integridad; el core no genera con él un registro persistido de sesión. `operationId` identifica la operación cuyos eventos se recogen.

En `choose`, `expectedStateHash` se comprueba mediante el adaptador de versionado configurado. No convierte una escritura posterior de base de datos en una comparación y escritura atómicas. Coordina esa escritura mediante el [contrato del store de sesión](https://docs.execkernel.org/es/reference/session-state-serialization/).

`deferEvents: true` devuelve el `RuntimeEventBatch` recogido sin publicarlo inmediatamente. Con el valor por defecto `false`, el motor publica antes de retornar. Consulta el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) para coordinar publicación y persistencia.

### Lectura de EngineResult

`EngineResult` expone las propiedades readonly `state: SessionState`, `payload: array<string, mixed>` y `eventBatch: ?RuntimeEventBatch = null`. El payload describe un nodo de decisión o una salida terminal; el estado conserva la posición de ejecución.

Este fragmento presupone que `$graph` es un grafo ya cargado cuyos idiomas permitidos incluyen `en`:

```php
use ExecKernel\Domain\Session\Context;

$result = $engine->start(
    graph: $graph,
    lang: 'en',
    context: new Context(['eligible' => false]),
    timestamp: 1700000000,
);

$stateToKeep = $result->state;
$payloadForYourApplication = $result->payload;
```

Tu aplicación representa el payload y conserva el estado devuelto para la siguiente operación. [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/) detalla sus campos.

Un idioma desconocido puede producir `UnknownLanguageException`; un nodo ausente, `NodeNotFoundException`; una navegación prohibida, `InvalidEdgeException` o `ForbiddenEdgeException`; y revisiones incompatibles, `VersionCompatibilityException`. Las políticas de bloqueo, integridad, contexto y rendimiento también pueden rechazar una operación. El [catálogo de errores](https://docs.execkernel.org/es/reference/error-codes-exceptions/) recoge códigos y datos asociados.

## Fachada de aplicación

`ExecKernelFacade::__construct(ExecKernel $engine, GraphLoaderInterface $loader)` une carga y ejecución.

| Firma | Comportamiento |
| --- | --- |
| `start(int\|string $graphCode, array\|Context\|null $initialContext = null, ?ContextValidationPolicy $contextPolicy = null): EngineResult` | Carga el grafo, convierte un array en `Context` y comienza con el idioma por defecto. Un `Context` existente conserva su propia política. |
| `next(int\|string $graphCode, SessionState $state, int $edgeId): EngineResult` | Carga el grafo, comprueba el código del estado y delega en `choose`. |
| `resume(int\|string $graphCode, SessionState $state): EngineResult` | Carga el grafo, comprueba el código del estado y regenera el payload. |

El idioma es `graph.defaultLang ?? ''`. Estos métodos no exponen idioma por llamada, timestamps, actualizaciones de contexto en `next`, identificadores de sesión ni eventos diferidos. Utiliza el motor directamente cuando tu aplicación necesite esas entradas. La fachada no guarda el resultado ni aporta un store.

## Contratos de grafo

`GraphLoaderInterface::load(string|int $graphCode): Graph` devuelve un grafo completo. La forma admitida del identificador y la búsqueda en la fuente dependen de su implementación; [loaders y repositorios](https://docs.execkernel.org/es/graphs/loaders-repositories/) explica las alternativas.

`Graph` exige `string $graphCode`, `array $nodesById` y `int $rootNodeId`. Los demás campos del constructor son:

| Campo | Valor por defecto | Contenido |
| --- | --- | --- |
| `graphId` | `null` | Correlación numérica heredada opcional; `graphCode` es la identidad canónica. |
| `edgesFrom` | `[]` | ID de nodo de origen → array de `Edge`. |
| `labelsByEdge` | `[]` | ID de arista → idioma → `EdgeLabel`. |
| `metadataByNode` | `[]` | ID de nodo → idioma → `Metadata`. |
| `outputsByNode` | `[]` | ID de nodo → array de `TerminalOutput`. |
| `conditionsByEdge` | `[]` | ID de arista → array de `Condition` o arrays declarativos de condición. |
| `defaultLang` | `null` | Idioma por defecto opcional. |
| `allowedLangs` | `[]` | Array de strings de idioma. |
| `graphWebhooks`, `webhooksByNode`, `webhooksByEdge` | `[]` | Lista del grafo y listas de webhooks indexadas por nodo y arista. |
| `graphVersion`, `dslVersion`, `schemaVersion` | `null` | Strings de versión opcionales. |

El grafo expone colecciones indexadas readonly, incluido `edgesById`, construido desde `edgesFrom`. El constructor exige una raíz existente no terminal y comprueba coherencia de índices, identificadores duplicados y referencias. La importación del schema realiza validaciones adicionales; construir objetos directamente e importar son puntos de entrada distintos.

| Tipo de valor | Constructor |
| --- | --- |
| `Node` | `(int $id, bool $isTerminal = false)` |
| `Edge` | `(int $id, int $fromNode, int $toNode)` |
| `EdgeLabel` | `(int $edgeId, string $lang, string $text, ?string $description = null, ?array $extras = null)` |
| `Metadata` | `(int $id, int $nodeId, string $lang, string $title, ?string $subtitle = null, ?string $description = null, ?array $extras = null)` |
| `TerminalOutput` | `(?int $nodeId = null, string $type = '', ?string $url = null, ?string $label = null, ?string $openBehavior = null, ?string $lang = null, ?string $content = null)` |
| `Condition` | `(string $rule, array $params = [], ?string $version = null)` |

`EdgeLabel` rechaza el texto vacío. `TerminalOutput` rechaza el tipo vacío pese a su valor por defecto, y un label no nulo compuesto solo por espacios. `Condition` rechaza una regla vacía, una versión en blanco y parámetros no declarativos. Los arrays descriptivos se copian como instantáneas. El [esquema de grafos](https://docs.execkernel.org/es/reference/graph-schema/) especifica la representación portable; la [construcción programática](https://docs.execkernel.org/es/graphs/programmatic-php/) muestra un grafo completo.

## Tipos de sesión y persistencia

`Context::__construct(array $values = [], ?ContextValidationPolicy $policy = null)` valida los valores de aplicación. `get(string $key, mixed $default = null): mixed` lee un valor; `all()` y `toArray()` devuelven el array. `with(string $key, mixed $value): self` y `merge(Context $other): self` devuelven contextos nuevos. La combinación conserva la política del contexto receptor y permite que el otro sustituya claves coincidentes.

```php
$original = new Context(['eligible' => false]);
$updated = $original->with('eligible', true);

// $original->get('eligible') es false.
// $updated->get('eligible') es true.
```

`History(array $edges = [], array $nodes = [], ?HistoryOverflowPolicy $overflowPolicy = null)` registra identificadores enteros. `withEdge` y `withNode` devuelven un historial nuevo; `hasEdge`, `hasNode`, `edges` y `nodes` permiten consultarlo.

`SessionState` exige `graphCode`, `currentNodeId`, `Context`, `History` y tres timestamps enteros: `createdAt`, `updatedAt` y `lastTransitionAt`. `graphVersion`, `dslVersion` y `flowId` son opcionales y valen `null` por defecto. El constructor rechaza la identidad vacía y un orden temporal incoherente. [Estado de sesión y contratos de serialización](https://docs.execkernel.org/es/reference/session-state-serialization/) especifica serialización, integridad y las operaciones `withNode`/`withContext`/`withHistory`.

| Firma del store | Contrato |
| --- | --- |
| `save(string $sessionId, SessionState $state): SessionPersistenceResult` | Devuelve el estado resultante e indica si se ha persistido. |
| `load(string $sessionId): ?SessionState` | Devuelve el estado o `null` si no está disponible. |
| `delete(string $sessionId): void` | Elimina el estado según la implementación. |
| `supportsConditionalWrites(): bool` | Capacidad opcional de `ConditionalSessionStoreInterface`. |
| `getStateHash(SessionState $state): string` | Calcula el token de estado del store condicional. |
| `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` | Un token no nulo debe coincidir con el estado persistido. |
| `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` | Confirma solo si la clave de sesión continúa ausente. |

`SessionPersistenceResult` expone las propiedades readonly `state`, `persisted: bool`, `stateHash: ?string = null` y `warnings: array = []`. Comprueba `persisted` antes de comunicar al usuario que la sesión se ha guardado. Las operaciones condicionales requieren una implementación y un bloqueo o proveedor que cooperen; [los modos de persistencia](https://docs.execkernel.org/es/state/session-stores/) explican sus garantías operativas.

## Eventos, extensiones y conversión de errores

El motor expone `on(string $event, callable $listener): void`, `onGraph(string $event, string $graphCode, callable $listener): void`, `onFlow(string $event, int $flowId, callable $listener): void` y `onSession(string $event, string $sessionId, callable $listener): void`. `attachRuntimeListener(RuntimeEventListenerInterface $listener)` y `addMonitor(RuntimeMonitorInterface $monitor)` también devuelven `void`. Los envelopes y contratos de registro están en el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) y la [referencia de extensiones](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

`resolveSessionGraph(Graph $graph, SessionState $state): Graph` aplica la decisión de compatibilidad o actualización configurada y devuelve el grafo resuelto. No persiste una sesión actualizada.

`toErrorResponse(Throwable $exception, ?int $flowId = null, ?string $sessionId = null, ?int $timestamp = null): array` crea el envelope de error del core y emite observaciones del fallo. No crea una respuesta HTTP. La [referencia de errores](https://docs.execkernel.org/es/reference/error-codes-exceptions/) distingue ese envelope de los errores SDK y de la API independiente.
