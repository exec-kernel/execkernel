---
title: "Interfaces PHP y tipos públicos de Core"
description: "Contratos de construcción, grafos, ejecución y persistencia para aplicaciones que integran Core PHP."
---

Puntos de entrada públicos de Core PHP, argumentos del factory, métodos de ejecución, tipos de valor y puertos. Para una primera ejecución, consulta [Inicio rápido con PHP local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/) o [Sesiones y contexto](https://docs.execkernel.org/es/guides/sessions-and-context/).

## Puntos de entrada y espacios de nombres

| Tipo | Espacio de nombres | Responsabilidad de la aplicación |
| --- | --- | --- |
| `ExecKernelFactory` | `ExecKernel\Infrastructure\Engine` | Proporcionar adaptadores y políticas opcionales y llamar a `build()`. |
| `ExecKernel`, `EngineResult` | `ExecKernel\Domain\Engine` | Proporcionar un grafo, las entradas de la operación y el estado de sesión; consumir el resultado. |
| `ExecKernelFacade` | `ExecKernel\Application` | Proporcionar un motor y un cargador; utilizar identificadores de grafo con `start`, `next` y `resume`. |
| `GraphLoaderInterface` y tipos de valor de grafo | `ExecKernel\Domain\Graph` | Cargar o construir un grafo antes de la ejecución. |
| `Context`, `History`, `SessionState` | `ExecKernel\Domain\Session` | Contener los datos de aplicación, el historial del recorrido y la posición actual. |
| `SessionStoreInterface` y resultados de persistencia | `ExecKernel\SessionStore` | Guardar, restaurar y eliminar estado mediante el almacén seleccionado. |

El motor no recibe ningún almacén como argumento. `EngineResult` representa el cálculo, no la confirmación de persistencia.

## Construir el motor

`ExecKernelFactory::build` admite los siguientes parámetros:

```php
public function build(
    array $customRules = [],
    ?EventBridgeInterface $eventBridge = null,
    ?PluginRegistry $pluginRegistry = null,
    ?TimeProvider $timeProvider = null,
    ?DateTimeEvaluator $dateTimeEvaluator = null,
    ?StopwatchInterface $stopwatch = null,
    ?int $sessionTtlSeconds = null,
    ?SessionExpirationPolicy $sessionExpirationPolicy = null,
    ?DebugPayloadBuilder $debugPayloadBuilder = null,
    ?LoggerAdapterInterface $logger = null,
    ?TraceAdapterInterface $traceEmitter = null,
    ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
    ?AuditLoggerInterface $auditLogger = null,
    ?MetricsAdapterInterface $metricsCollector = null,
    ?SessionLockInterface $sessionLock = null,
    ?StateVersioningInterface $stateVersioning = null,
    ?HistoryOverflowPolicy $historyOverflowPolicy = null,
    ?SandboxDriverInterface $sandboxDriver = null,
    ?SessionIntegrityInterface $sessionIntegrity = null,
    ?FlowSecurityPolicy $securityPolicy = null,
    ?PayloadSanitizerInterface $payloadSanitizer = null,
    ?SessionVersionUpgradePolicyInterface $versionUpgradePolicy = null,
    PerformanceBudget $performanceBudget = new PerformanceBudget(),
): ExecKernel;
```

Los tipos del motor y tiempo están en `Domain\Engine`; los tipos de sesión en `Domain\Session`; los de seguridad en `Domain\Security`; los adaptadores de observabilidad en `Observability`; y la interfaz de actualización en `Domain\Versioning`, todos bajo `ExecKernel\`. Consulta [Configuración, valores predeterminados y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/#construcción-del-motor-y-política-de-sesión) para conocer la finalidad, los valores predeterminados efectivos y los valores admitidos de estos argumentos.

La construcción directa requiere `Navigator`, `PayloadBuilder` y `FlowEventsDispatcher`. El navegador, su evaluador y su circuit breaker de ciclos, y el motor deben compartir el mismo dispatcher; una composición incoherente lanza `InvalidArgumentException`. Utiliza preferentemente el factory salvo que tu aplicación necesite componer explícitamente esos componentes.

## Firmas de ejecución

Las siguientes firmas pertenecen a `ExecKernel\Domain\Engine\ExecKernel`. `Graph`, `Context` y `SessionState` hacen referencia a los espacios de nombres anteriores.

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
| `start` | Empieza en `graph.rootNodeId`. Crea el contexto y el historial y devuelve el payload actual. |
| `choose` | Aplica una actualización de contexto propuesta y valida la arista seleccionada antes de devolver el siguiente estado y payload. El estado de entrada permanece como valor anterior de quien realiza la llamada. |
| `resume` | Comprueba la compatibilidad grafo/sesión y la caducidad; después devuelve el estado actual y un payload regenerado sin elegir ninguna arista. Una política de actualización puede resolver un grafo que coincida con la revisión de la sesión; cambiar el estado serializado se rechaza con `EK-GRAPH-060` y motivo `revision_change_requires_confirmed_transition`. |
| `getPayload` | Construye una consulta previa utilizando el estado proporcionado y contexto propuesto opcional. Devuelve únicamente el payload, por lo que las actualizaciones propuestas no constituyen un estado de sustitución devuelto. Publica sus eventos recopilados. |

`timestamp`: segundos Unix; prevalece sobre el reloj. `sessionId`: correlación y contexto opcional de bloqueo/integridad, no un registro de sesión almacenado. `operationId`: identidad de la operación del evento.

`choose.expectedStateHash` lo comprueba el adaptador de versionado configurado, no una escritura atómica en un almacén independiente. Consulta [persistencia condicional](https://docs.execkernel.org/es/reference/session-state-serialization/).

`deferEvents: true` devuelve el `RuntimeEventBatch` recopilado sin publicar; false publica antes de retornar. Consulta el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/).

### EngineResult

`EngineResult` expone `state: SessionState`, `payload: array<string, mixed>` y `eventBatch: ?RuntimeEventBatch = null` de solo lectura. El payload describe un nodo de decisión o una salida terminal; el estado contiene la posición de ejecución.

Campos del payload: [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) para los fallos de idioma, nodo, navegación, revisión, bloqueo, integridad, contexto y límites.

## La fachada de aplicación

`ExecKernelFacade::__construct(ExecKernel $engine, GraphLoaderInterface $loader)` vincula la carga con la ejecución.

| Firma | Comportamiento |
| --- | --- |
| `start(int\|string $graphCode, array\|Context\|null $initialContext = null, ?ContextValidationPolicy $contextPolicy = null): EngineResult` | Carga el grafo, convierte un array en `Context` e inicia con su idioma predeterminado. Un `Context` existente conserva su propia política. |
| `next(int\|string $graphCode, SessionState $state, int $edgeId): EngineResult` | Carga el grafo, comprueba el código de grafo del estado y delega en `choose`. |
| `resume(int\|string $graphCode, SessionState $state): EngineResult` | Carga el grafo, comprueba el código de grafo del estado y regenera el payload. |

El idioma es `graph.defaultLang ?? ''`. Estos métodos de fachada no exponen el idioma por llamada, los instantes, las actualizaciones de contexto en `next`, los ID de sesión ni los eventos aplazados. Utiliza el motor subyacente cuando tu aplicación necesite esas entradas. La fachada no guarda el resultado ni proporciona un almacén de sesiones.

## Contratos de grafos

`GraphLoaderInterface::load(string|int $graphCode): Graph` devuelve un grafo completamente cargado. La forma admitida de identificador y la búsqueda en el origen corresponden a su implementación; [cargadores y repositorios](https://docs.execkernel.org/es/guides/loading-graphs/) explica las opciones.

`Graph` requiere `string $graphCode`, `array $nodesById` y `int $rootNodeId`. Los demás campos de su constructor son:

| Campo | Valor predeterminado | Contenido |
| --- | --- | --- |
| `graphId` | `null` | Correlación numérica anterior opcional; `graphCode` es la identidad canónica. |
| `edgesFrom` | `[]` | ID del nodo de origen → array de `Edge`. |
| `labelsByEdge` | `[]` | ID de arista → idioma → `EdgeLabel`. |
| `metadataByNode` | `[]` | ID de nodo → idioma → `Metadata`. |
| `outputsByNode` | `[]` | ID de nodo → array de `TerminalOutput`. |
| `conditionsByEdge` | `[]` | ID de arista → array de `Condition` o arrays declarativos de condiciones. |
| `defaultLang` | `null` | Idioma predeterminado opcional. |
| `allowedLangs` | `[]` | Array de cadenas de idioma. |
| `graphWebhooks`, `webhooksByNode`, `webhooksByEdge` | `[]` | Lista de webhooks del grafo y listas de webhooks indexadas por nodo/arista. |
| `graphVersion`, `dslVersion`, `schemaVersion` | `null` | Cadenas de versión opcionales. |

El grafo expone colecciones indexadas de solo lectura, incluida `edgesById` construida a partir de `edgesFrom`. Su constructor requiere una raíz existente no terminal y comprueba la coherencia de índices, los identificadores duplicados y las referencias. La importación de esquemas realiza más validaciones; la construcción directa de objetos y la importación son puntos de entrada distintos.

| Tipo de valor | Constructor |
| --- | --- |
| `Node` | `(int $id, bool $isTerminal = false)` |
| `Edge` | `(int $id, int $fromNode, int $toNode)` |
| `EdgeLabel` | `(int $edgeId, string $lang, string $text, ?string $description = null, ?array $extras = null)` |
| `Metadata` | `(int $id, int $nodeId, string $lang, string $title, ?string $subtitle = null, ?string $description = null, ?array $extras = null)` |
| `TerminalOutput` | `(?int $nodeId = null, string $type = '', ?string $url = null, ?string $label = null, ?string $openBehavior = null, ?string $lang = null, ?string $content = null)` |
| `Condition` | `(string $rule, array $params = [], ?string $version = null)` |

`EdgeLabel` rechaza un texto vacío. `TerminalOutput` rechaza un tipo vacío pese al valor predeterminado de su constructor, y una etiqueta no nula compuesta solo por espacios. `Condition` rechaza una regla vacía, una versión en blanco y parámetros no declarativos. Los arrays descriptivos se guardan como instantáneas. El [esquema de grafos](https://docs.execkernel.org/es/reference/graph-schema/) especifica la representación portable; la [construcción programática](https://docs.execkernel.org/es/guides/building-graphs/) muestra un grafo completo.

## Tipos de valor de sesión y persistencia

`Context::__construct(array $values = [], ?ContextValidationPolicy $policy = null)` valida los valores de la aplicación. `get(string $key, mixed $default = null): mixed` lee un valor; `all()` y `toArray()` devuelven el array. `with(string $key, mixed $value): self` y `merge(Context $other): self` devuelven nuevos contextos. La combinación conserva la política del contexto receptor y permite que el otro contexto sustituya las claves coincidentes.

```php
$original = new Context(['eligible' => false]);
$updated = $original->with('eligible', true);

// $original->get('eligible') is false.
// $updated->get('eligible') is true.
```

`History(array $edges = [], array $nodes = [], ?HistoryOverflowPolicy $overflowPolicy = null)` registra identificadores enteros. `withEdge` y `withNode` devuelven un historial nuevo; `hasEdge`, `hasNode`, `edges` y `nodes` lo consultan.

`SessionState` requiere `graphCode`, `currentNodeId`, `Context`, `History` y tres instantes enteros: `createdAt`, `updatedAt` y `lastTransitionAt`. Los `graphVersion`, `dslVersion` y `flowId` opcionales toman el valor predeterminado `null`. Su constructor rechaza una identidad de grafo en blanco o un orden de instantes incoherente. La serialización, integridad y operaciones `withNode`/`withContext`/`withHistory` se especifican en [Contratos de estado y serialización de sesiones](https://docs.execkernel.org/es/reference/session-state-serialization/).

| Firma del almacén | Contrato |
| --- | --- |
| `save(string $sessionId, SessionState $state): SessionPersistenceResult` | Devuelve el estado resultante y si se ha persistido. |
| `load(string $sessionId): ?SessionState` | Devuelve el estado o `null` cuando no está disponible. |
| `delete(string $sessionId): void` | Elimina el estado almacenado según la implementación. |
| `supportsConditionalWrites(): bool` | Capacidad `ConditionalSessionStoreInterface` opcional. |
| `getStateHash(SessionState $state): string` | Calcula el token de estado del almacén condicional. |
| `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` | Un token no nulo debe coincidir con el estado persistido. |
| `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` | Confirma solo si la clave de sesión sigue ausente. |

`SessionPersistenceResult`: `state`, `persisted: bool`, `stateHash: ?string = null` y `warnings: array = []` de solo lectura. Las escrituras condicionales requieren un almacén/proveedor que coopere. Consulta [Almacenar sesiones](https://docs.execkernel.org/es/guides/session-storage/).

## Eventos, extensiones y conversión de errores

El motor expone `on(string $event, callable $listener): void`, `onGraph(string $event, string $graphCode, callable $listener): void`, `onFlow(string $event, int $flowId, callable $listener): void` y `onSession(string $event, string $sessionId, callable $listener): void`. `attachRuntimeListener(RuntimeEventListenerInterface $listener)` y `addMonitor(RuntimeMonitorInterface $monitor)` también devuelven `void`. Los envoltorios de los listeners y los contratos de registro están en el [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) y la [referencia de extensiones](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

`resolveSessionGraph(Graph $graph, SessionState $state): Graph` aplica la decisión de compatibilidad/actualización configurada y devuelve el grafo resuelto. No persiste una sesión actualizada.

`toErrorResponse(Throwable $exception, ?int $flowId = null, ?string $sessionId = null, ?int $timestamp = null): array` crea el envoltorio de error de Core y emite observaciones de error. No crea una respuesta HTTP. La [referencia de errores](https://docs.execkernel.org/es/reference/error-codes-exceptions/) distingue ese envoltorio de los errores SDK y de la API independiente.
