---
title: "Core PHP interfaces and public types"
description: "Construction, graph, execution and persistence contracts for applications embedding the PHP core."
---

Public Core PHP entry points, factory arguments, execution methods, value types and ports. For a first execution, see [Local PHP quick start](https://docs.execkernel.org/getting-started/local-php-quickstart/) or [Sessions and context](https://docs.execkernel.org/guides/sessions-and-context/).

## Entry points and namespaces

| Type | Namespace | Application responsibility |
| --- | --- | --- |
| `ExecKernelFactory` | `ExecKernel\Infrastructure\Engine` | Supply optional adapters and policies, then call `build()`. |
| `ExecKernel`, `EngineResult` | `ExecKernel\Domain\Engine` | Supply a graph, operation inputs and session state; consume the result. |
| `ExecKernelFacade` | `ExecKernel\Application` | Supply an engine and loader; use graph identifiers with `start`, `next` and `resume`. |
| `GraphLoaderInterface` and graph value types | `ExecKernel\Domain\Graph` | Load or construct a graph before execution. |
| `Context`, `History`, `SessionState` | `ExecKernel\Domain\Session` | Carry application data, traversal history and the current position. |
| `SessionStoreInterface` and persistence results | `ExecKernel\SessionStore` | Save, restore and delete state through a selected store. |

The engine has no store argument. `EngineResult` represents calculation, not persistence confirmation.

## Constructing the engine

`ExecKernelFactory::build` accepts the following parameters:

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

Engine and time types are in `Domain\Engine`; session types in `Domain\Session`; security types in `Domain\Security`; observability adapters in `Observability`; the upgrade interface in `Domain\Versioning`, all under `ExecKernel\`. See [Configuration, defaults and limits](https://docs.execkernel.org/reference/configuration-defaults-limits/#engine-construction-and-session-policy) for the purpose, effective defaults and accepted values of these arguments.

Direct construction requires `Navigator`, `PayloadBuilder` and `FlowEventsDispatcher`. The navigator, its evaluator and cycle breaker, and the engine must share the same dispatcher; inconsistent composition throws `InvalidArgumentException`. Prefer the factory unless your application needs to compose those components explicitly.

## Execution signatures

The following signatures belong to `ExecKernel\Domain\Engine\ExecKernel`. `Graph`, `Context` and `SessionState` refer to the namespaces above.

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

| Operation | State and result |
| --- | --- |
| `start` | Starts at `graph.rootNodeId`. Creates context and history, then returns the current payload. |
| `choose` | Applies a candidate context update and validates the selected edge before returning the next state and payload. The input state remains the caller's previous value. |
| `resume` | Checks graph/session compatibility and expiration, then returns the current state and a regenerated payload without choosing an edge. An upgrade policy can resolve a graph matching the session revision; changing the serialized state is rejected with `EK-GRAPH-060` and reason `revision_change_requires_confirmed_transition`. |
| `getPayload` | Builds a preview using the supplied state and optional candidate context. Returns only the payload, so candidate updates are not a returned replacement state. It publishes its collected events. |

`timestamp`: Unix seconds; overrides the clock. `sessionId`: correlation and optional lock/integrity context, not a stored session record. `operationId`: identity of the event operation.

`choose.expectedStateHash` is checked by the configured versioning adapter, not an atomic write to a separate store. See [conditional persistence](https://docs.execkernel.org/reference/session-state-serialization/).

`deferEvents: true` returns the collected `RuntimeEventBatch` without publishing; false publishes before return. See [event catalogue](https://docs.execkernel.org/reference/events-catalogue/).

### EngineResult

`EngineResult` exposes readonly `state: SessionState`, `payload: array<string, mixed>` and `eventBatch: ?RuntimeEventBatch = null`. The payload describes a decision node or terminal output; the state carries the execution position.

Payload fields: [Node and terminal payloads](https://docs.execkernel.org/reference/node-terminal-payloads/).

See [Error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/) for language, node, navigation, revision, lock, integrity, context and budget failures.

## The application facade

`ExecKernelFacade::__construct(ExecKernel $engine, GraphLoaderInterface $loader)` binds loading to execution.

| Signature | Behavior |
| --- | --- |
| `start(int\|string $graphCode, array\|Context\|null $initialContext = null, ?ContextValidationPolicy $contextPolicy = null): EngineResult` | Loads the graph, converts an array to `Context` and starts with its default language. An existing `Context` retains its own policy. |
| `next(int\|string $graphCode, SessionState $state, int $edgeId): EngineResult` | Loads the graph, verifies the state's graph code and delegates to `choose`. |
| `resume(int\|string $graphCode, SessionState $state): EngineResult` | Loads the graph, verifies the state's graph code and regenerates the payload. |

The language is `graph.defaultLang ?? ''`. These facade methods do not expose per-call language, timestamps, context updates on `next`, session IDs or deferred events. Use the underlying engine when your application needs those inputs. The facade neither saves the result nor supplies a session store.

## Graph contracts

`GraphLoaderInterface::load(string|int $graphCode): Graph` returns a fully loaded graph. The accepted identifier form and source lookup belong to its implementation; [loaders and repositories](https://docs.execkernel.org/guides/loading-graphs/) explains the choices.

`Graph` requires `string $graphCode`, `array $nodesById` and `int $rootNodeId`. Its remaining constructor fields are:

| Field | Default | Contents |
| --- | --- | --- |
| `graphId` | `null` | Optional legacy numeric correlation; `graphCode` is canonical identity. |
| `edgesFrom` | `[]` | Origin node ID → array of `Edge`. |
| `labelsByEdge` | `[]` | Edge ID → language → `EdgeLabel`. |
| `metadataByNode` | `[]` | Node ID → language → `Metadata`. |
| `outputsByNode` | `[]` | Node ID → array of `TerminalOutput`. |
| `conditionsByEdge` | `[]` | Edge ID → array of `Condition` or declarative condition arrays. |
| `defaultLang` | `null` | Optional default language. |
| `allowedLangs` | `[]` | Array of language strings. |
| `graphWebhooks`, `webhooksByNode`, `webhooksByEdge` | `[]` | Graph-level list and node/edge-indexed webhook lists. |
| `graphVersion`, `dslVersion`, `schemaVersion` | `null` | Optional version strings. |

The graph exposes readonly indexed collections, including `edgesById` built from `edgesFrom`. Its constructor requires an existing nonterminal root and checks index consistency, duplicate identifiers and references. Schema import performs further validation; direct object construction and importing are distinct entry points.

| Value type | Constructor |
| --- | --- |
| `Node` | `(int $id, bool $isTerminal = false)` |
| `Edge` | `(int $id, int $fromNode, int $toNode)` |
| `EdgeLabel` | `(int $edgeId, string $lang, string $text, ?string $description = null, ?array $extras = null)` |
| `Metadata` | `(int $id, int $nodeId, string $lang, string $title, ?string $subtitle = null, ?string $description = null, ?array $extras = null)` |
| `TerminalOutput` | `(?int $nodeId = null, string $type = '', ?string $url = null, ?string $label = null, ?string $openBehavior = null, ?string $lang = null, ?string $content = null)` |
| `Condition` | `(string $rule, array $params = [], ?string $version = null)` |

`EdgeLabel` rejects an empty text. `TerminalOutput` rejects an empty type despite its constructor default, and a non-null blank label. `Condition` rejects an empty rule, blank version and non-declarative parameters. Descriptive arrays are snapshotted. The [graph schema](https://docs.execkernel.org/reference/graph-schema/) specifies the portable representation; [programmatic construction](https://docs.execkernel.org/guides/building-graphs/) shows a complete graph.

## Session value types and persistence

`Context::__construct(array $values = [], ?ContextValidationPolicy $policy = null)` validates the application values. `get(string $key, mixed $default = null): mixed` reads a value; `all()` and `toArray()` return the array. `with(string $key, mixed $value): self` and `merge(Context $other): self` return new contexts. Merge keeps the receiving context's policy and lets the other context replace matching keys.

```php
$original = new Context(['eligible' => false]);
$updated = $original->with('eligible', true);

// $original->get('eligible') is false.
// $updated->get('eligible') is true.
```

`History(array $edges = [], array $nodes = [], ?HistoryOverflowPolicy $overflowPolicy = null)` records integer identifiers. `withEdge` and `withNode` return a new history; `hasEdge`, `hasNode`, `edges` and `nodes` inspect it.

`SessionState` requires `graphCode`, `currentNodeId`, `Context`, `History` and three integer timestamps: `createdAt`, `updatedAt` and `lastTransitionAt`. Optional `graphVersion`, `dslVersion` and `flowId` default to `null`. Its constructor rejects blank graph identity or inconsistent timestamp order. Serialization, integrity and the `withNode`/`withContext`/`withHistory` operations are specified in [Session state and serialization contracts](https://docs.execkernel.org/reference/session-state-serialization/).

| Store signature | Contract |
| --- | --- |
| `save(string $sessionId, SessionState $state): SessionPersistenceResult` | Returns the resulting state and whether it was persisted. |
| `load(string $sessionId): ?SessionState` | Returns state or `null` when unavailable. |
| `delete(string $sessionId): void` | Removes the stored state according to the implementation. |
| `supportsConditionalWrites(): bool` | Optional `ConditionalSessionStoreInterface` capability. |
| `getStateHash(SessionState $state): string` | Computes the conditional store's state token. |
| `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` | A non-null token must match the persisted state. |
| `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` | Commits only if the session key is still absent. |

`SessionPersistenceResult`: readonly `state`, `persisted: bool`, `stateHash: ?string = null`, `warnings: array = []`. Conditional writes require a cooperating store/provider. See [Storing sessions](https://docs.execkernel.org/guides/session-storage/).

## Events, extensions and error conversion

The engine exposes `on(string $event, callable $listener): void`, `onGraph(string $event, string $graphCode, callable $listener): void`, `onFlow(string $event, int $flowId, callable $listener): void` and `onSession(string $event, string $sessionId, callable $listener): void`. `attachRuntimeListener(RuntimeEventListenerInterface $listener)` and `addMonitor(RuntimeMonitorInterface $monitor)` also return `void`. Listener envelopes and registration contracts are in the [event catalogue](https://docs.execkernel.org/reference/events-catalogue/) and [extension reference](https://docs.execkernel.org/reference/plugin-extension-contracts/).

`resolveSessionGraph(Graph $graph, SessionState $state): Graph` applies the configured compatibility/upgrade decision and returns the resolved graph. It does not persist an upgraded session.

`toErrorResponse(Throwable $exception, ?int $flowId = null, ?string $sessionId = null, ?int $timestamp = null): array` creates the core error envelope and emits error observations. It does not create an HTTP response. The [error reference](https://docs.execkernel.org/reference/error-codes-exceptions/) distinguishes that envelope from SDK errors and the standalone API.
