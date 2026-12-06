<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\HistoryOverflowPolicy;
use ExecKernel\Domain\Session\NullSessionLock;
use ExecKernel\Domain\Session\NullSessionIntegrity;
use ExecKernel\Domain\Session\NullStateVersioning;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Domain\Session\SessionIntegrityInterface;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\SessionVersionMismatch;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;
use ExecKernel\Observability\AuditEvent;
use ExecKernel\Observability\AuditLoggerInterface;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\NullAuditLogger;
use ExecKernel\Observability\NullExecKernelLogger;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\SafeTraceAdapter;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Observability\TraceLevel;
use ExecKernel\Exception\NodeNotFoundException;
use ExecKernel\Exception\NodeExecutionTimeExceededException;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Exception\VersionCompatibilityException;

/**
 * Orquesta la navegación determinista del grafo y la generación de payloads,
 * integrando seguridad, auditoría, métricas y eventos del runtime.
 *
 * Parámetros principales: Navigator, PayloadBuilder y FlowEventsDispatcher,
 * con adaptadores opcionales de observabilidad y políticas de sesión.
 *
 * Excepciones relevantes: NodeNotFoundException, SessionLockNotAcquiredException,
 * SessionStateSizeExceededException, UnknownLanguageException,
 * PayloadTooLargeException y VersionCompatibilityException.
 */
final class ExecKernel
{
    private const LOG_CODE_SESSION_STARTED = 'EK-ENGINE-SESSION-START';
    private const LOG_CODE_NAVIGATION_STEP = 'EK-ENGINE-NAVIGATION-STEP';
    private const LOG_CODE_ENGINE_ERROR = 'EK-ENGINE-ERROR';
    private const LOG_CODE_INTERNAL_ERROR = 'EK-ENGINE-INTERNAL-ERROR';
    private const LOG_CODE_TERMINAL_REACHED = 'EK-ENGINE-TERMINAL-REACHED';

    private LoggerAdapterInterface $logger;
    private TraceAdapterInterface $traceEmitter;
    private ErrorTelemetryEmitterInterface $errorTelemetryEmitter;
    private AuditLoggerInterface $auditLogger;
    private MetricsAdapterInterface $metricsCollector;
    private ?TimeProvider $timeProvider;
    private SessionLockInterface $sessionLock;
    private StateVersioningInterface $stateVersioning;
    private HistoryOverflowPolicy $historyOverflowPolicy;
    private SessionIntegrityInterface $sessionIntegrity;
    private ?SessionVersionUpgradePolicyInterface $versionUpgradePolicy;
    /** @var list<PayloadOutputHookInterface> */
    private array $outputHooks=[];
    private readonly StopwatchInterface $stopwatch;

    /**
     * Inicializa el motor con sus dependencias de navegación, payloads y eventos.
     *
     * Parámetros principales: $navigator, $payloadBuilder, $dispatcher y
     * adaptadores opcionales de logging, tracing, métricas y seguridad.
     * El $timeProvider es opcional y solo se usa como fallback determinista
     * cuando el caller no pasa timestamps explícitos.
     *
     * Excepciones relevantes: no se definen excepciones propias en el constructor.
     */
    public function __construct(
        private readonly Navigator $navigator,
        private readonly PayloadBuilder $payloadBuilder,
        private readonly FlowEventsDispatcher $dispatcher,
        private readonly ?DebugPayloadBuilder $debugPayloadBuilder = null,
        private readonly ?PluginRegistry $pluginRegistry = null,
        ?LoggerAdapterInterface $logger = null,
        ?TraceAdapterInterface $traceEmitter = null,
        ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?AuditLoggerInterface $auditLogger = null,
        ?MetricsAdapterInterface $metricsCollector = null,
        ?SessionLockInterface $sessionLock = null,
        ?StateVersioningInterface $stateVersioning = null,
        ?HistoryOverflowPolicy $historyOverflowPolicy = null,
        ?FlowSecurityPolicy $securityPolicy = null,
        ?SessionIntegrityInterface $sessionIntegrity = null,
        ?SessionVersionUpgradePolicyInterface $versionUpgradePolicy = null,
        ?TimeProvider $timeProvider = null,
        ?StopwatchInterface $stopwatch = null,
        private readonly PerformanceBudget $performanceBudget = new PerformanceBudget(),
    ) {
        if (!$navigator->usesDispatcher($dispatcher)) {
            throw new \InvalidArgumentException('Runtime components must share one event dispatcher.');
        }
        $this->logger = $logger ?? new NullExecKernelLogger();
        $this->traceEmitter = SafeTraceAdapter::wrap($traceEmitter);
        $dispatcher->configureTraceSource($this->traceEmitter);
        $this->errorTelemetryEmitter = RateLimitedErrorTelemetryEmitter::wrap($errorTelemetryEmitter);
        $this->auditLogger = $auditLogger ?? new NullAuditLogger();
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
        \ExecKernel\Observability\RuntimeMetricsListener::install($dispatcher,$this->metricsCollector);
        $this->timeProvider = $timeProvider;
        $this->stopwatch=$stopwatch ?? new MonotonicStopwatch();
        $this->sessionLock = $sessionLock ?? new NullSessionLock();
        $this->stateVersioning = $stateVersioning ?? new NullStateVersioning();
        $this->historyOverflowPolicy = $historyOverflowPolicy ?? HistoryOverflowPolicy::PRESERVE;
        $this->sessionIntegrity = $sessionIntegrity ?? new NullSessionIntegrity();
        $this->versionUpgradePolicy = $versionUpgradePolicy;

        if ($securityPolicy instanceof FlowSecurityPolicy) {
            $this->navigator->setSecurityPolicy($securityPolicy);
        }

        if ($this->pluginRegistry instanceof PluginRegistry) {
            $this->outputHooks=$this->pluginRegistry->instantiateOutputHooks();
            $this->navigator->initializePlugins($this->pluginRegistry);
        }
    }

    /**
     * Registra un listener global para eventos del motor.
     *
     * Parámetros principales: $event (nombre del evento) y $listener (callback).
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function on(string $event, callable $listener): void
    {
        $this->dispatcher->on($event, $listener);
    }

    /**
     * Registra un listener acotado a un flujo específico.
     *
     * Parámetros principales: $event, $flowId y $listener.
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function onFlow(string $event, int $flowId, callable $listener): void
    {
        $this->dispatcher->onFlow($event, $flowId, $listener);
    }

    /**
     * Registra un listener acotado a una sesión concreta.
     *
     * Parámetros principales: $event, $sessionId y $listener.
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function onGraph(string $event,string $graphCode,callable $listener): void
    {
        $this->dispatcher->onGraph($event,$graphCode,$listener);
    }

    private function executeWithEvents(string $kind,Graph $graph,?string $sessionId,int $timestamp,
        callable $run,bool $deferEvents,?string $operationId): EngineResult
    {
        $timer=$this->stopwatch->start();
        [$result,$batch]=$this->dispatcher->collectOperation($kind,$graph->graphCode,$sessionId,$timestamp,
            function()use($run,$timer,$kind,$sessionId,$timestamp):EngineResult {
                $result=$run();
                $this->assertOperationBudget($timer,$kind,$result->state,$sessionId,$timestamp);
                return $result;
            },$operationId,$graph->graphVersion);
        $result=new EngineResult($result->state,$result->payload,$batch);
        if (!$deferEvents) {
            $batch->publish();
        }
        return $result;
    }

    private function assertOperationBudget(StopwatchRunningInterface $timer,string $kind,SessionState $state,
        ?string $sessionId,int $timestamp):void
    {
        $duration=BudgetDuration::elapsed($timer);
        if ($this->performanceBudget->operationMaxMs === null || $duration <= $this->performanceBudget->operationMaxMs) { return; }
        $exception=new NodeExecutionTimeExceededException($duration,$this->performanceBudget->operationMaxMs,
            nodeId:$state->currentNodeId,scope:$kind);
        $this->safeLog('warning','Runtime calculation exceeded budget',$exception->context,
            $exception->ekCode,$state->flowId,$sessionId,$state->currentNodeId,null,$timestamp);
        $this->emitErrorTelemetryEvent($exception->ekCode,$exception->getMessage(),$exception->context,
            $state->flowId,$sessionId,$timestamp);
        throw $exception;
    }

    public function onSession(string $event, string $sessionId, callable $listener): void
    {
        $this->dispatcher->onSession($event, $sessionId, $listener);
    }

    /**
     * Suscribe un listener que conoce el contrato de eventos de runtime.
     *
     * Parámetros principales: $listener (suscriptor del dispatcher).
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function attachRuntimeListener(RuntimeEventListenerInterface $listener): void
    {
        $this->dispatcher->attachRuntimeListener($listener);
    }

    /**
     * Añade un monitor de runtime para observar eventos y métricas.
     *
     * Parámetros principales: $monitor.
     *
     * Excepciones relevantes: no se definen excepciones propias.
     */
    public function addMonitor(RuntimeMonitorInterface $monitor): void
    {
        $this->dispatcher->addMonitor($monitor);
    }

    /**
     * Inicia una sesión desde un nodo raíz y devuelve el estado con su payload.
     *
     * Parámetros principales: $graph, $lang, $context y $sessionId. El inicio viene de Graph::rootNodeId.
     * $sessionId y $timestamp deben ser proporcionados por la capa llamante para
     * conservar determinismo.
     *
     * Excepciones relevantes: NodeNotFoundException, SessionLockNotAcquiredException,
     * SessionStateSizeExceededException, UnknownLanguageException,
     * PayloadTooLargeException.
     */
    public function start(
        Graph $graph,string $lang,?Context $context=null,bool $debug=false,
        ?string $sessionId=null,?int $timestamp=null,bool $deferEvents=false,?string $operationId=null,
    ): EngineResult {
        $timestamp=$this->resolveTimestamp($timestamp);
        return $this->executeWithEvents('start',$graph,$sessionId,$timestamp,
            fn()=> $this->startOperation($graph,$lang,$context,$debug,$sessionId,$timestamp),$deferEvents,$operationId);
    }

    private function startOperation(
        Graph $graph,
        string $lang,
        ?Context $context = null,
        bool $debug = false,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): EngineResult
    {
        // Reject invalid presentation input before creating a session or
        // emitting any successful start/transition events.
        $this->assertLangAllowed($graph, $lang);
        $resolvedTimestamp = $this->resolveTimestamp($timestamp);
        $rootNodeId = $graph->rootNodeId;
        $lockAcquired = $this->acquireSessionLock($sessionId, $graph->graphId, $rootNodeId, null, $resolvedTimestamp);

        try {
            $this->dispatcher->dispatch('engine.start', [], $graph->graphId, $sessionId, $resolvedTimestamp);

            $node = $graph->nodesById[$rootNodeId] ?? null;
            if (!$node instanceof Node) {
                throw new NodeNotFoundException($rootNodeId);
            }

            $history = new History([], [$rootNodeId], $this->historyOverflowPolicy);
            $context = $this->applyContextPolicy($context);
            $state = new SessionState(
                $graph->graphCode,
                $rootNodeId,
                $context,
                $history,
                $resolvedTimestamp,
                $resolvedTimestamp,
                $resolvedTimestamp,
                $graph->graphVersion,
                $graph->dslVersion,
                $graph->graphId,
            );

            $this->emitTrace('engine.start', [
                'flow_id' => $state->flowId,
                'node_id' => $state->currentNodeId,
                'lang' => $lang,
            ], $state, $sessionId, $resolvedTimestamp);

            $this->assertSessionStateWithinPolicy($state);
            $this->navigator->assertSessionIsActive($state, $sessionId, $resolvedTimestamp);

            $this->dispatcher->dispatch('engine.started', [
                'node' => $state->currentNodeId,
            ], $state->flowId, $sessionId, $resolvedTimestamp);


            $this->audit('SESSION_STARTED', $sessionId, [
                'flow_id' => $state->flowId,
                'node_id' => $state->currentNodeId,
            ], $resolvedTimestamp);

            $this->safeLog(
                'info',
                'Session started',
                [
                    'flow_id' => $state->flowId,
                ],
                self::LOG_CODE_SESSION_STARTED,
                $state->flowId,
                $sessionId,
                $state->currentNodeId,
                null,
                $resolvedTimestamp,
            );

            $payload = $this->buildPayload($graph, $state, $lang, $debug, $sessionId, $resolvedTimestamp);
            $this->audit('NODE_VISITED', $sessionId, [
                'flow_id' => $state->flowId,
                'node_id' => $state->currentNodeId,
            ], $resolvedTimestamp);
            $this->emitNodeEnter($payload, $state, $sessionId, $resolvedTimestamp);
            $sessionPayload = $this->serializeSession($state, $sessionId, $resolvedTimestamp);
            $availableEdges = $this->extractAvailableEdgesFromPayload($payload);

            $this->dispatcher->dispatch('runtime.session_started', [
                'session' => $sessionPayload,
                'node' => $state->currentNodeId,
                'payload_type' => $payload['type'] ?? null,
                'available_edges' => $availableEdges,
                'lang' => $lang,
            ], $state->flowId, $sessionId, $resolvedTimestamp);

            $this->dispatcher->dispatch('session.created', [
                'session' => $sessionPayload,
            ], $state->flowId, $sessionId, $resolvedTimestamp);

            $this->dispatchTerminalReached($payload, $state, $sessionId, $resolvedTimestamp);

            return new EngineResult($state, $payload);
        } finally {
            $this->releaseSessionLock($sessionId, $lockAcquired);
        }
    }

    private function applyContextPolicy(?Context $context): Context
    {
        $policy = $this->navigator->securityPolicy()->contextPolicy();

        if (!$context instanceof Context) {
            return new Context([], $policy);
        }

        if ($policy === null) {
            return $context;
        }

        return Context::fromArray($context->all(), $policy);
    }

    /**
     * Ejecuta una transición de navegación y devuelve el nuevo estado con payload.
     *
     * Parámetros principales: $graph, $state, $edgeId, $lang y $contextUpdates.
     *
     * Excepciones relevantes: SessionLockNotAcquiredException,
     * SessionPersistenceConflictException, VersionCompatibilityException,
     * SessionStateSizeExceededException, UnknownLanguageException,
     * PayloadTooLargeException.
     */
    public function choose(
        Graph $graph,SessionState $state,int $edgeId,string $lang,?Context $contextUpdates=null,
        bool $debug=false,?string $sessionId=null,?int $timestamp=null,?string $expectedStateHash=null,
        bool $deferEvents=false,?string $operationId=null,
    ): EngineResult {
        $timestamp=$this->resolveTimestamp($timestamp);
        return $this->executeWithEvents('choose',$graph,$sessionId,$timestamp,
            fn()=> $this->chooseOperation($graph,$state,$edgeId,$lang,$contextUpdates,$debug,$sessionId,$timestamp,$expectedStateHash),
            $deferEvents,$operationId);
    }

    private function chooseOperation(
        Graph $graph,
        SessionState $state,
        int $edgeId,
        string $lang,
        ?Context $contextUpdates = null,
        bool $debug = false,
        ?string $sessionId = null,
        ?int $timestamp = null,
        ?string $expectedStateHash = null,
    ): EngineResult
    {
        $state->assertGraphCode($graph->graphCode);
        $resolvedTimestamp = $this->resolveTimestamp($timestamp);
        $lockAcquired = $this->acquireSessionLock(
            $sessionId,
            $state->flowId,
            $state->currentNodeId,
            $edgeId,
            $resolvedTimestamp,
        );

        try {
            // Check the original persisted snapshot before a resolver can
            // propose a different revision. A resolver cannot repair a stale token.
            $this->assertStateVersion($sessionId, $state, $expectedStateHash, $resolvedTimestamp, $edgeId);
            [$graph, $state] = $this->assertGraphVersionMatchesState($graph, $state, allowRevisionChange:true);
            $this->dispatcher->bindOperationGraphRevision($graph->graphCode,$graph->graphVersion);
            $this->dispatcher->dispatch('engine.choose', [], $state->flowId, $sessionId, $resolvedTimestamp);
            $this->assertLangAllowed($graph, $lang);

            $nextState = $this->navigator->navigate(
                $graph,
                $state,
                $edgeId,
                $contextUpdates,
                $sessionId,
                $resolvedTimestamp,
            );

            $this->assertSessionStateWithinPolicy($nextState);

            $this->emitTrace('engine.choose', [
                'flow_id' => $nextState->flowId,
                'edge_id' => $edgeId,
                'from' => $state->currentNodeId,
                'to' => $nextState->currentNodeId,
                'lang' => $lang,
            ], $nextState, $sessionId, $resolvedTimestamp);

            $this->dispatcher->dispatch('engine.transitioned', [
                'edge' => $edgeId,
                'from_node' => $state->currentNodeId,
                'to_node' => $nextState->currentNodeId,
                'session' => $nextState->toArray(),
            ], $nextState->flowId, $sessionId, $resolvedTimestamp);

            $this->safeLog(
                'info',
                'Navigation step',
                [
                    'from_node' => $state->currentNodeId,
                    'to_node' => $nextState->currentNodeId,
                ],
                self::LOG_CODE_NAVIGATION_STEP,
                $nextState->flowId,
                $sessionId,
                $state->currentNodeId,
                $edgeId,
                $resolvedTimestamp,
            );

            $payload = $this->buildPayload($graph, $nextState, $lang, $debug, $sessionId, $resolvedTimestamp);
            $this->emitNodeEnter($payload, $nextState, $sessionId, $resolvedTimestamp);
            $sessionPayload = $this->serializeSession($nextState, $sessionId, $resolvedTimestamp, false);
            $availableEdges = $this->extractAvailableEdgesFromPayload($payload);

            $this->dispatcher->dispatch('runtime.node_visited', [
                'node' => $nextState->currentNodeId,
                'payload_type' => $payload['type'] ?? null,
                'session' => $sessionPayload,
                'available_edges' => $availableEdges,
            ], $nextState->flowId, $sessionId, $resolvedTimestamp);

            $this->dispatchTerminalReached($payload, $nextState, $sessionId, $resolvedTimestamp);
            $this->dispatchSessionFinishedIfTerminal(
                $payload,
                $nextState,
                $sessionPayload,
                $sessionId,
                $resolvedTimestamp,
            );

            return new EngineResult($nextState, $payload);
        } finally {
            $this->releaseSessionLock($sessionId, $lockAcquired);
        }
    }

    /**
     * Construye una vista provisional sin avanzar ni consolidar el contexto.
     *
     * Parámetros principales: $graph, $state y $lang.
     *
     * Excepciones relevantes: VersionCompatibilityException,
     * UnknownLanguageException, PayloadTooLargeException.
     *
     * @return array<string, mixed>
     */
    public function getPayload(
        Graph $graph,SessionState $state,string $lang,bool $debug=false,?int $timestamp=null,
        ?Context $contextUpdates=null,?string $operationId=null,
    ): array {
        $timestamp=$this->resolveTimestamp($timestamp);
        $timer=$this->stopwatch->start();
        [$payload,$batch]=$this->dispatcher->collectOperation('preview',$graph->graphCode,null,$timestamp,
            function()use($graph,$state,$lang,$debug,$timestamp,$contextUpdates,$timer):array {
                $payload=$this->getPayloadOperation($graph,$state,$lang,$debug,$timestamp,$contextUpdates);
                $this->assertOperationBudget($timer,'preview',$state,null,$timestamp);
                return $payload;
            },$operationId,$graph->graphVersion);
        $batch->publish();
        return $payload;
    }

    private function getPayloadOperation(
        Graph $graph,
        SessionState $state,
        string $lang,
        bool $debug = false,
        ?int $timestamp = null,
        ?Context $contextUpdates = null,
    ): array
    {
        [$graph, $state] = $this->assertGraphVersionMatchesState($graph, $state);
        $this->dispatcher->bindOperationGraphRevision($graph->graphCode,$graph->graphVersion);
        $this->assertLangAllowed($graph, $lang);
        $resolvedTimestamp = $this->resolveTimestamp($timestamp);
        // An expired decision node can be inspected with blocked options.
        // A terminal has no options to mark; do not return expired outputs.
        if (($graph->nodesById[$state->currentNodeId] ?? null)?->isTerminal === true) {
            $this->navigator->assertSessionIsActive($state, null, $resolvedTimestamp, false);
        }
        $candidate = $this->navigator->prepareContextCandidate($state, $contextUpdates);

        return $this->buildPayload($graph, $candidate, $lang, $debug, null, $resolvedTimestamp);
    }

    private function acquireSessionLock(
        ?string $sessionId,
        ?int $flowId,
        ?int $nodeId,
        ?int $edgeId,
        ?int $timestamp,
    ): bool {
        if ($sessionId === null) {
            return false;
        }

        $acquired = false;

        try {
            $acquired = $this->sessionLock->acquire($sessionId);
        } catch (\Throwable) {
            $acquired = false;
        }

        if ($acquired) {
            return true;
        }

        $exception = new SessionLockNotAcquiredException($sessionId);
        $this->recordConcurrencyError($exception->ekCode, $flowId, $sessionId, $nodeId, $edgeId, $timestamp, $exception->context);

        throw $exception;
    }

    private function releaseSessionLock(?string $sessionId, bool $lockAcquired): void
    {
        if ($sessionId === null || $lockAcquired === false) {
            return;
        }

        try {
            $this->sessionLock->release($sessionId);
        } catch (\Throwable) {
            // Lock release must never affect engine flow.
        }
    }

    private function assertStateVersion(
        ?string $sessionId,
        SessionState $state,
        ?string $expectedHash,
        ?int $timestamp,
        ?int $edgeId,
    ): void {
        if ($sessionId === null) {
            return;
        }

        try {
            $this->stateVersioning->assertVersion($sessionId, $state, $expectedHash);
        } catch (SessionPersistenceConflictException $exception) {
            $this->recordConcurrencyError(
                $exception->ekCode,
                $state->flowId,
                $sessionId,
                $state->currentNodeId,
                $edgeId,
                $timestamp,
                $exception->context,
            );

            throw $exception;
        }
    }

    /**
     * Reanuda una sesión ya existente y devuelve el payload asociado.
     *
     * Parámetros principales: $graph, $state, $lang y $sessionId.
     *
     * Excepciones relevantes: VersionCompatibilityException,
     * SessionStateSizeExceededException, UnknownLanguageException,
     * PayloadTooLargeException.
     *
     * @return array<string, mixed>
     */
    public function resume(
        Graph $graph,SessionState $state,string $lang,bool $debug=false,?string $sessionId=null,
        ?int $timestamp=null,bool $deferEvents=false,?string $operationId=null,
    ): EngineResult {
        $timestamp=$this->resolveTimestamp($timestamp);
        return $this->executeWithEvents('resume',$graph,$sessionId,$timestamp,
            fn()=> $this->resumeOperation($graph,$state,$lang,$debug,$sessionId,$timestamp),$deferEvents,$operationId);
    }

    private function resumeOperation(
        Graph $graph,
        SessionState $state,
        string $lang,
        bool $debug = false,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): EngineResult {
        $resolvedTimestamp = $this->resolveTimestamp($timestamp);
        [$graph, $state] = $this->assertGraphVersionMatchesState($graph, $state);
        $this->dispatcher->bindOperationGraphRevision($graph->graphCode,$graph->graphVersion);
        $this->assertLangAllowed($graph, $lang);
        $this->navigator->assertSessionIsActive($state, $sessionId, $resolvedTimestamp);
        $candidate = $this->navigator->prepareContextCandidate($state);

        $payload = $this->buildPayload($graph, $candidate, $lang, $debug, $sessionId, $resolvedTimestamp);

        $this->audit('SESSION_RESTORED', $sessionId, [
            'flow_id' => $state->flowId,
            'node_id' => $state->currentNodeId,
        ], $resolvedTimestamp);
        $sessionPayload = $this->serializeSession($state, $sessionId, $resolvedTimestamp);
        $availableEdges = $this->extractAvailableEdgesFromPayload($payload);
        $this->dispatcher->dispatch('session.restored', [
            'session' => $sessionPayload,
            'payload_type' => $payload['type'] ?? null,
        ], $state->flowId, $sessionId, $resolvedTimestamp);

        $this->dispatcher->dispatch('runtime.session_resumed', [
            'session' => $sessionPayload,
            'node' => $state->currentNodeId,
            'payload_type' => $payload['type'] ?? null,
            'available_edges' => $availableEdges,
            'lang' => $lang,
        ], $state->flowId, $sessionId, $resolvedTimestamp);

        return new EngineResult($state, $payload);
    }

    /**
     * Convierte una excepción en una respuesta de error serializable.
     *
     * Parámetros principales: $exception, $flowId, $sessionId y $timestamp.
     *
     * Excepciones relevantes: no se definen excepciones propias.
     *
     * @return array<string, mixed>
     */
    public function toErrorResponse(
        \Throwable $exception,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): array {
        $resolvedTimestamp = $this->resolveTimestamp($timestamp);
        if ($exception instanceof \ExecKernel\Exception\ExecKernelException) {
            $payload = $this->formatErrorPayload($exception, $resolvedTimestamp);

            $this->dispatcher->dispatch('runtime.error_detected', [
                'error' => $payload['error'],
                'exception' => $exception::class,
            ], $flowId, $sessionId, $resolvedTimestamp);


            $this->dispatcher->dispatch('engine.error', [
                'error' => $payload['error'],
                'exception' => $exception::class,
            ], $flowId, $sessionId, $resolvedTimestamp);

            $this->emitTrace('engine.error', [
                'flow_id' => $flowId,
                'exception' => $exception::class,
                'error' => $payload['error'] ?? [],
            ], null, $sessionId, $resolvedTimestamp);

            $this->safeLog(
                'error',
                'Engine error',
                [
                    'exception_class' => $exception::class,
                    'message' => $exception->getMessage(),
                ],
                $payload['error']['ek_code'] ?? self::LOG_CODE_ENGINE_ERROR,
                $flowId,
                $sessionId,
                null,
                null,
                $resolvedTimestamp,
            );

            $this->emitErrorTelemetryEvent(
                $exception->ekCode,
                $exception->getMessage(),
                $exception->context,
                $flowId,
                $sessionId,
                $resolvedTimestamp,
            );

            $this->audit('UNCAUGHT_EXCEPTION', $sessionId, [
                'flow_id' => $flowId,
                'ek_code' => $exception->ekCode,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ], $resolvedTimestamp);

            return $payload;
        }

        $payload = $this->formatFatalErrorPayload($exception, $resolvedTimestamp);

        $this->dispatcher->dispatch('runtime.fatal_error', [
            'error' => $payload['error'],
            'exception' => $exception::class,
        ], $flowId, $sessionId, $resolvedTimestamp);


        $this->dispatcher->dispatch('engine.error', [
            'error' => $payload['error'],
            'exception' => $exception::class,
        ], $flowId, $sessionId, $resolvedTimestamp);

        $this->emitTrace('engine.error', [
            'flow_id' => $flowId,
            'exception' => $exception::class,
            'error' => $payload['error'] ?? [],
        ], null, $sessionId, $resolvedTimestamp);

        $this->safeLog(
            'critical',
            'Internal engine error',
            [
                'exception_class' => $exception::class,
                'message' => $exception->getMessage(),
            ],
            $payload['error']['ek_code'] ?? self::LOG_CODE_INTERNAL_ERROR,
            $flowId,
            $sessionId,
            null,
            null,
            $resolvedTimestamp,
        );

        $this->emitErrorTelemetryEvent(
            'EK-INT-999',
            'Unexpected error.',
            ['exception' => $exception::class],
            $flowId,
            $sessionId,
            $resolvedTimestamp,
        );

        $this->audit('UNCAUGHT_EXCEPTION', $sessionId, [
            'flow_id' => $flowId,
            'ek_code' => 'EK-INT-999',
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ], $resolvedTimestamp);

        return $payload;
    }

    /**
     * @return array<string, mixed>
     *
     * Incluye `integrity` cuando hay un SessionIntegrityInterface activo. Este
     * campo debe persistirse junto al payload y validarse al restaurar
     * (SessionState::fromArray) o se lanzará SessionIntegrityException.
     */
    private function serializeSession(
        SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
        bool $emitEvent = true,
    ): array
    {
        $payload = $state->toArray();

        $signature = $this->sessionIntegrity->sign($state);
        if ($signature !== '') {
            $payload['integrity'] = $signature;
        }

        if ($emitEvent) {
            $this->dispatcher->dispatch('session.serialized', [
                'session' => $payload,
            ], $state->flowId, $sessionId, $timestamp);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchTerminalReached(
        array $payload,
        SessionState $state,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void
    {
        if (($payload['type'] ?? null) !== 'terminal') {
            return;
        }

        $flowId = $state->flowId;

        $this->dispatcher->dispatch('terminal.reached', [
            'node' => $payload['node_id'] ?? null,
            'outputs' => $payload['outputs'] ?? [],
            'session' => $state->toArray(),
        ], $flowId, $sessionId, $timestamp);

        $this->dispatcher->dispatch('engine.terminal.reached', [
            'node' => $payload['node_id'] ?? null,
            'outputs' => $payload['outputs'] ?? [],
            'session' => $state->toArray(),
        ], $flowId, $sessionId, $timestamp);

        $this->emitTerminalReached($payload, $sessionId, $timestamp);

        $outputs = $payload['outputs'] ?? [];
        $this->audit('TERMINAL_REACHED', $sessionId, [
            'flow_id' => $flowId,
            'node_id' => $payload['node_id'] ?? null,
            'outputs' => $outputs,
        ], $timestamp);
        $this->safeLog(
            'info',
            'Terminal node reached',
            [
                'outputs_count' => is_countable($outputs) ? count($outputs) : null,
            ],
            self::LOG_CODE_TERMINAL_REACHED,
            $flowId,
            $sessionId,
            $payload['node_id'] ?? null,
            null,
            $timestamp,
        );
    }

    private function dispatchSessionFinishedIfTerminal(
        array $payload,
        SessionState $state,
        ?array $sessionPayload,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        if (($payload['type'] ?? null) !== 'terminal') {
            return;
        }

        $sessionPayload = $sessionPayload ?? $this->serializeSession($state, $sessionId, $timestamp);

        $this->dispatcher->dispatch('runtime.session_finished', [
            'node' => $state->currentNodeId,
            'session' => $sessionPayload,
        ], $state->flowId, $sessionId, $timestamp);


        $this->audit('SESSION_TERMINATED', $sessionId, [
            'flow_id' => $state->flowId,
            'node_id' => $state->currentNodeId,
        ], $timestamp);
    }

    /**
     * @return array{error: array<string, mixed>}
     */
    private function formatErrorPayload(\ExecKernel\Exception\ExecKernelException $exception, ?int $timestamp): array
    {
        $error = [
            'ek_code' => $exception->ekCode,
            'message' => $exception->getMessage(),
            'severity' => $exception->severity,
            'context' => $exception->context,
            'hint' => $exception->hint,
        ];

        if ($timestamp !== null) {
            $error['timestamp'] = $timestamp;
        }

        return ['error' => $error];
    }

    /**
     * @return array{error: array<string, mixed>}
     */
    private function formatFatalErrorPayload(\Throwable $exception, ?int $timestamp): array
    {
        $error = [
            'ek_code' => 'EK-INT-999',
            'message' => 'Unexpected error.',
            'severity' => 'FATAL',
            'context' => [
                'exception' => $exception::class,
            ],
        ];

        if ($timestamp !== null) {
            $error['timestamp'] = $timestamp;
        }

        return ['error' => $error];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(
        Graph $graph,
        SessionState $state,
        string $lang,
        bool $debug,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): array
    {
        $this->assertLangAllowed($graph, $lang);

        $timestamp = $this->resolveTimestamp($timestamp);
        $presentationTimer=$this->stopwatch->start();
        $availability = $this->navigator->previewEdges($graph, $state, $timestamp);
        $buildDurationMs = null;
        $payload = $this->payloadBuilder->build($graph, $state, $lang, $buildDurationMs, $availability);

        foreach ($this->outputHooks as $hook) {
            $payload = $hook->apply($graph,$state,$lang,$payload);
        }
        if ($this->outputHooks!==[]) {
            $payload=\ExecKernel\Domain\Graph\DeclarativeArray::snapshot($payload);
        }

        $payload = $this->reconcileEdgeAvailability($graph, $state, $payload, $availability);
        if ($this->outputHooks!==[]) {
            $this->validateHookOutputs($payload,$state);
        }

        if ($debug && $this->debugPayloadBuilder instanceof DebugPayloadBuilder) {
            $payload = $this->debugPayloadBuilder->extend($graph, $state, $payload, $availability);
        }

        PayloadBudgetValidator::assertWithinBudget($payload, $state->currentNodeId);
        $buildDurationMs=BudgetDuration::elapsed($presentationTimer);

        $this->dispatcher->dispatch('payload.build', [
            'payload_type' => $payload['type'] ?? null,
            'duration_ms' => $buildDurationMs,
            'node_id' => $state->currentNodeId,
        ], $state->flowId, $sessionId, $timestamp);

        $this->emitTrace('payload.build', [
            'flow_id' => $state->flowId,
            'node_id' => $state->currentNodeId,
            'payload_type' => $payload['type'] ?? null,
            'duration_ms' => $buildDurationMs,
        ], $state, $sessionId, $timestamp);


        return $payload;
    }

    /**
     * Output hooks may customize presentation but cannot forge edge
     * topology or turn a blocked transition into an enabled option.
     * @param array<int, EdgeAvailability> $availability
     */
    private function validateHookOutputs(array $payload,SessionState $state): void
    {
        if (($payload['type'] ?? null)!=='terminal') {
            if (array_key_exists('outputs',$payload)) {
                throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook added outputs to a decision node.');
            }
            return;
        }
        $outputs=$payload['outputs'] ?? null;
        if (!is_array($outputs) || !array_is_list($outputs)) {
            throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook returned invalid output list.');
        }
        $registry=$this->pluginRegistry?->terminalOutputRegistry() ?? TerminalOutputRegistry::default();
        foreach ($outputs as $output) {
            if (!is_array($output) || (isset($output['node_id']) && $output['node_id']!==$state->currentNodeId)
                || (isset($output['label']) && (!is_string($output['label']) || trim($output['label'])===''))) {
                throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook returned invalid terminal output.');
            }
            foreach (['url','content','lang','open_behavior'] as $key) {
                if (isset($output[$key]) && !is_string($output[$key])) {
                    throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook returned invalid output field.');
                }
            }
            $type = $output['type'] ?? null;
            if (!is_string($type) || $type === '') {
                throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook returned no valid output type.');
            }
            if (!$registry->hasType($type)) {
                throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook returned an unknown output type.', [
                    'node_id' => $state->currentNodeId,
                    'output_type' => $type,
                ]);
            }
            if (!$registry->validate($output)) {
                throw new \ExecKernel\Exception\InvalidOutputFormatException('Output hook payload rejected by its type validator.', [
                    'node_id' => $state->currentNodeId,
                    'output_type' => $type,
                ]);
            }
        }
    }

    private function reconcileEdgeAvailability(Graph $graph, SessionState $state, array $payload, array $availability): array
    {
        $node = $graph->nodesById[$state->currentNodeId];
        $type = $node->isTerminal ? 'terminal' : 'node';
        if (($payload['type'] ?? null) !== $type || ($payload['node_id'] ?? null) !== $state->currentNodeId) {
            throw new \ExecKernel\Exception\InvalidGraphStructureException('Payload hook changed the node or its type.');
        }
        if ($node->isTerminal) {
            if (array_key_exists('edges', $payload)) {
                throw new \ExecKernel\Exception\InvalidGraphStructureException('Terminal payload contains edges.');
            }
            return $payload;
        }

        if (!is_array($payload['edges'] ?? null) || !array_is_list($payload['edges'])) {
            throw new \ExecKernel\Exception\InvalidGraphStructureException('Invalid edge payload.');
        }
        $seen = [];
        foreach ($payload['edges'] as &$entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (!is_int($id) || isset($seen[$id]) || !isset($availability[$id])) {
                throw new \ExecKernel\Exception\InvalidGraphStructureException('Payload hook added an invalid edge.');
            }
            $edge = $graph->edgesById[$id];
            if (($entry['from'] ?? null) !== $edge->fromNode || ($entry['to'] ?? null) !== $edge->toNode) {
                throw new \ExecKernel\Exception\InvalidGraphStructureException('Payload hook changed the topology.');
            }
            $seen[$id] = true;
            $entry = array_replace($entry, $availability[$id]->toPayload());
        }
        unset($entry);
        return $payload;
    }

    private function assertLangAllowed(Graph $graph, string $lang): void
    {
        $policy = $this->navigator->securityPolicy();
        $graphAllows = $graph->allowedLangs === [] || in_array($lang, $graph->allowedLangs, true);
        if ($graphAllows && $policy->allowsLang($lang)) {
            return;
        }

        $allowed = $graph->allowedLangs === [] ? $policy->allowedLangs : $graph->allowedLangs;
        if ($graph->allowedLangs !== [] && $policy->allowedLangs !== []) {
            $allowed = array_values(array_intersect($graph->allowedLangs, $policy->allowedLangs));
        }
        throw new UnknownLanguageException($lang, $allowed);
    }

    private function assertSessionStateWithinPolicy(SessionState $state): void
    {
        $this->navigator->securityPolicy()->assertSessionStateSize($state);
    }

    /**
     * @return array{0: Graph, 1: SessionState}
     */
    private function assertGraphVersionMatchesState(Graph $graph, SessionState $state, bool $allowRevisionChange=false): array
    {
        $state->assertGraphCode($graph->graphCode);
        $mismatch = new SessionVersionMismatch(
            $graph,$state,$graph->graphVersion,$state->graphVersion,$graph->dslVersion,$state->dslVersion,
        );
        if (!$mismatch->hasGraphMismatch() && !$mismatch->hasDslMismatch()) return [$graph,$state];
        if (!$this->versionUpgradePolicy instanceof SessionVersionUpgradePolicyInterface) {
            $state->assertGraphRevision($graph);
        }
        try {
            $decision = $this->versionUpgradePolicy->resolve($mismatch);
        } catch (\Throwable) {
            throw new VersionCompatibilityException('Could not resolve the session revision.', ['reason'=>'version_resolution_failed']);
        }
        if (!$decision->allowed) {
            $message = $decision->message ?? $this->defaultVersionMismatchMessage($mismatch);
            $context = array_merge($mismatch->context(), $decision->context);
            throw new VersionCompatibilityException($message, $context);
        }
        $resolvedGraph = $decision->graph ?? $graph;
        $resolvedState = $decision->state ?? $state;
        // The decision must resolve the mismatch, not waive it.
        $state->assertGraphCode($resolvedGraph->graphCode);
        $resolvedState->assertGraphRevision($resolvedGraph);
        if ($resolvedState->toArray() !== $state->toArray()) {
            if (!$allowRevisionChange) {
                throw new VersionCompatibilityException('A read operation cannot migrate the session.',
                    ['reason'=>'revision_change_requires_confirmed_transition']);
            }
            if (($state->graphVersion!==null&&$resolvedState->graphVersion===null)
                ||($state->dslVersion!==null&&$resolvedState->dslVersion===null)) {
                throw new VersionCompatibilityException('The version policy cannot remove a known revision.',
                    ['reason'=>'revision_resolution_erased_version']);
            }
            $before=$state->toArray();
            $after=$resolvedState->toArray();
            unset($before['graph_version'],$before['dsl_version'],$after['graph_version'],$after['dsl_version']);
            if ($before !== $after) {
                throw new VersionCompatibilityException('The version policy cannot rewrite the session.',
                    ['reason'=>'revision_resolution_changed_state']);
            }
            // Only revision-only upgrades with complete compatible history
            // belong here. Structural remaps require an explicit external
            // migration of a trusted snapshot, never a navigation shortcut.
            $this->assertRevisionHistory($resolvedGraph,$resolvedState);
            // Retain the original Context policy and History objects. Equal
            // wire data does not imply equal non-serialized configuration.
            $resolvedState=new SessionState(
                $state->graphCode,$state->currentNodeId,$state->context,$state->history,
                $state->createdAt,$state->updatedAt,$state->lastTransitionAt,
                $resolvedState->graphVersion,$resolvedState->dslVersion,$state->flowId,
            );
        } else {
            $resolvedState=$state;
        }
        return [$resolvedGraph, $resolvedState];
    }

    /** Resolve a pinned graph for read-only consumers such as status. */
    public function resolveSessionGraph(Graph $graph, SessionState $state): Graph
    {
        return $this->assertGraphVersionMatchesState($graph,$state)[0];
    }

    private function assertRevisionHistory(Graph $graph,SessionState $state):void
    {
        $nodes=$state->history->nodes();
        $edges=$state->history->edges();
        $invalid=static fn()=>new VersionCompatibilityException('History does not match the proposed revision.',
            ['reason'=>'revision_history_incompatible']);
        if (!array_is_list($nodes)||!array_is_list($edges)||count($nodes)!==count($edges)+1 || $nodes[0]!==$graph->rootNodeId
            || $nodes[array_key_last($nodes)]!==$state->currentNodeId) throw $invalid();
        foreach($nodes as $id) {
            if (!isset($graph->nodesById[$id])) throw $invalid();
        }
        foreach($edges as $index=>$id) {
            $edge=$graph->edgesById[$id]??null;
            if ($edge===null||$edge->fromNode!==$nodes[$index]||$edge->toNode!==$nodes[$index+1]) throw $invalid();
        }
    }

    private function defaultVersionMismatchMessage(SessionVersionMismatch $mismatch): string
    {
        if ($mismatch->hasGraphMismatch()) {
            return 'Graph version is incompatible with the session.';
        }

        return 'DSL version is incompatible with the session.';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function safeLog(
        string $level,
        string $message,
        array $context = [],
        ?string $ekCode = null,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $nodeId = null,
        ?int $edgeId = null,
        ?int $timestamp = null,
    ): void
    {
        if ($this->logger instanceof \ExecKernel\Observability\NullExecKernelLogger) { return; }
        try {
            $data=\ExecKernel\Observability\ObservationData::fields($this->buildLogContext(
                $context,$ekCode,$flowId,$sessionId,$nodeId,$edgeId,$timestamp,
            ));
            $phase=in_array($ekCode,[self::LOG_CODE_SESSION_STARTED,self::LOG_CODE_NAVIGATION_STEP,self::LOG_CODE_TERMINAL_REACHED],true)
                ? 'result':'diagnostic';
            $this->dispatcher->observe('log',$phase,$data,
                fn(array $record)=>$this->logger->log($level,$message,$record));
        } catch (\Throwable) {
            // Optional observations must not affect runtime.
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildLogContext(
        array $context,
        ?string $ekCode,
        ?int $flowId,
        ?string $sessionId,
        ?int $nodeId,
        ?int $edgeId,
        ?int $timestamp,
    ): array {
        $metadata = [
            'ek_code' => $ekCode,
            'timestamp' => $this->formatTimestamp($timestamp),
            'flow_id' => $flowId,
            'session_id' => $sessionId,
            'node_id' => $nodeId,
            'edge_id' => $edgeId,
        ];

        $metadata += $this->dispatcher->traceIdentity();

        return $metadata + $context;
    }

    private function formatTimestamp(?int $timestamp): string
    {
        $dateTime = $timestamp === null
            ? $this->timeProvider->now()
            : (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));

        return $dateTime->format(DATE_ATOM);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitNodeEnter(
        array $payload,
        SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        $metadata = [
            'title' => $payload['title'] ?? null,
            'subtitle' => $payload['subtitle'] ?? null,
            'description' => $payload['description'] ?? null,
            'extras' => $payload['extras'] ?? null,
        ];


        $tracePayload = [
            'flow_id' => $state->flowId,
            'node_id' => $state->currentNodeId,
            'metadata' => $metadata,
        ];

        if (TraceLevel::isDebug($this->traceEmitter->level())) {
            $tracePayload['context'] = $state->context->all();
            $tracePayload['edges'] = $this->extractAvailableEdgesFromPayload($payload);
        }

        $this->emitTrace('NodeEnter', $tracePayload, $state, $sessionId, $timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitTerminalReached(array $payload, ?string $sessionId, ?int $timestamp): void
    {
        $nodeId = $payload['node_id'] ?? null;
        if (!is_int($nodeId)) {
            return;
        }

        $outputs = $payload['outputs'] ?? [];
        $output = null;
        if (is_array($outputs) && $outputs !== []) {
            $output = $outputs[0] ?? null;
        }

        $tracePayload = [
            'node_id' => $nodeId,
            'output' => $output,
        ];

        if (TraceLevel::isDebug($this->traceEmitter->level())) {
            $tracePayload['outputs'] = $outputs;
        }

        $this->emitTrace('TerminalReached', $tracePayload, null, $sessionId, $timestamp);
    }

    private function recordCounter(string $metricName, array $labels, int $amount = 1): void
    {
        $projection=$this->dispatcher->metricProjection($this->metricsCollector);
        if ($projection===null) { return; }
        $this->dispatcher->observe('metric','diagnostic',$labels+['metric_name'=>$metricName,'metric_value'=>$amount],
            fn(array $p)=>$projection->measure($metricName,$amount,$p,false));
    }

    private function recordConcurrencyError(
        string $ekCode,
        ?int $flowId,
        ?string $sessionId,
        ?int $nodeId,
        ?int $edgeId,
        ?int $timestamp,
        array $context,
    ): void {
        $this->recordCounter(RuntimeMetricNames::CONCURRENCY_ERRORS, [
            'flow_id' => $flowId,
            'error_code' => $ekCode,
        ]);


        $this->safeLog(
            'warning',
            'Concurrency guard triggered',
            $context,
            $ekCode,
            $flowId,
            $sessionId,
            $nodeId,
            $edgeId,
            $timestamp,
        );

        $this->emitErrorTelemetryEvent($ekCode, 'Concurrency guard triggered', $context, $flowId, $sessionId, $timestamp);
    }


    /**
     * @param array<string, mixed> $payload
     */
    private function emitTrace(
        string $event,
        array $payload,
        ?SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        if (!$this->traceEmitter->shouldEmit($event)) {
            return;
        }

        $identity=$this->dispatcher->traceIdentity();

        $resolvedTimestamp = $this->resolveTraceTimestamp($state, $timestamp);
        if ($resolvedTimestamp === null) {
            return;
        }

        $trace = [
            'ts' => $this->formatTraceTimestamp($resolvedTimestamp),
            'session_id' => $sessionId,
            'event' => $event,
            'payload' => $payload,
        ];

        $this->safeTrace($trace+$identity);
    }

    private function resolveTraceTimestamp(?SessionState $state, ?int $timestamp): ?int
    {
        if ($timestamp !== null) {
            return $timestamp;
        }

        if ($state instanceof SessionState) {
            return $state->updatedAt;
        }

        return null;
    }

    private function formatTraceTimestamp(int $timestamp): string
    {
        $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));

        return $date->format('Y-m-d\\TH:i:s.v\\Z');
    }

    /**
     * @param array<string, mixed> $trace
     */
    private function safeTrace(array $trace): void
    {
        try {
            $record=\ExecKernel\Observability\ObservationData::fields($trace);
            $record['payload']=\ExecKernel\Observability\ObservationData::fields(
                is_array($trace['payload'] ?? null) ? $trace['payload'] : []);
            $event=$trace['event'] ?? '';
            $phase=in_array($event,['EdgeSelected','StateTransition','NodeEnter','TerminalReached'],true)
                || ($event==='navigator.transition' && ($record['payload']['result'] ?? null)==='passed')
                ? 'result':'diagnostic';
            $this->dispatcher->observe('trace',$phase,$record,fn(array $data)=>$this->traceEmitter->emit($data));
        } catch (\Throwable) {
            // Optional tracing must not affect runtime.
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function emitErrorTelemetryEvent(
        string $ekCode,
        string $message,
        array $context,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        $event = ErrorTelemetryEventBuilder::build(
            $ekCode,
            $message,
            $context,
            $flowId,
            $sessionId,
            $timestamp,
            traceAdapter:$this->dispatcher->hasOperation()?null:$this->traceEmitter,
        );

        $this->safeErrorTelemetry($event);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function safeErrorTelemetry(array $event): void
    {
        try {
            $event=\ExecKernel\Observability\ErrorTelemetrySanitizer::sanitizeEvent($event);
            $this->dispatcher->observe('error','diagnostic',$event,
                fn(array $data)=>$this->errorTelemetryEmitter->emit($data));
        } catch (\Throwable) {
            // Optional telemetry must not affect runtime.
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, int>
     */
    private function extractAvailableEdgesFromPayload(array $payload): array
    {
        if (($payload['type'] ?? null) !== 'node') {
            return [];
        }

        $edges = $payload['edges'] ?? null;
        if (!is_array($edges)) {
            return [];
        }

        $ids = [];
        foreach ($edges as $edge) {
            if (!is_array($edge) || ($edge['enabled'] ?? false) !== true) {
                continue;
            }

            $edgeId = $edge['id'] ?? null;
            if (is_int($edgeId) || is_numeric($edgeId)) {
                $ids[] = (int) $edgeId;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function audit(
        string $event,
        ?string $sessionId,
        array $data,
        ?int $timestamp,
    ): void {
        if ($sessionId === null || $sessionId === '') {
            return;
        }

        if ($this->auditLogger instanceof \ExecKernel\Observability\NullAuditLogger) { return; }
        try {
            $record=\ExecKernel\Observability\ObservationData::fields($data);
            $record['session_id']=$sessionId;
            $record['timestamp']=$this->resolveAuditTimestamp($timestamp)->getTimestamp();
            $phase=in_array($event,[
                'SESSION_STARTED','SESSION_RESTORED','SESSION_SAVED','SESSION_TERMINATED',
                'NODE_VISITED','EDGE_TAKEN','TERMINAL_REACHED',
            ],true) ? 'result':'diagnostic';
            $this->dispatcher->observe('audit',$phase,$record,function(array $record)use($event,$sessionId):void {
                $at=(new DateTimeImmutable('@'.$record['timestamp']))->setTimezone(new DateTimeZone('UTC'));
                $this->safeAuditLog(new AuditEvent($event,$this->resolveAuditEkCode($event),$sessionId,$record,$at));
            });
        } catch (\Throwable) {
            // Audit is best effort, not a transaction prerequisite.
        }
    }

    private function resolveAuditTimestamp(?int $timestamp): DateTimeImmutable
    {
        if ($timestamp !== null) {
            $resolved = new DateTimeImmutable('@' . $timestamp);
            return $resolved->setTimezone(new DateTimeZone('UTC'));
        }

        return $this->timeProvider->now();
    }

    private function resolveTimestamp(?int $timestamp): int
    {
        if ($timestamp !== null) {
            return $timestamp;
        }

        return $this->timeProvider?->now()->getTimestamp() ?? $this->navigator->resolveTimestamp(null);
    }

    private function safeAuditLog(AuditEvent $event, bool $allowFailureEvent = true): void
    {
        try {
            $this->auditLogger->log($event);
        } catch (\Throwable $exception) {
            if (!$allowFailureEvent) {
                return;
            }

            $failureEvent = new AuditEvent(
                'AUDIT_LOG_FAILURE',
                $this->resolveAuditEkCode('AUDIT_LOG_FAILURE'),
                $event->sessionId,
                [
                    'failed_event' => $event->event,
                    'exception' => $exception::class,
                    'event_phase' => 'diagnostic',
                ] + array_intersect_key($event->data,array_flip(['graph_code','session_id','operation_id','operation_kind','observation_id','timestamp'])),
                $event->timestamp,
            );

            $this->safeAuditLog($failureEvent, false);
        }
    }

    private function resolveAuditEkCode(string $event): string
    {
        return match ($event) {
            'SESSION_STARTED' => 'EK-AUD-100',
            'SESSION_RESTORED' => 'EK-AUD-101',
            'SESSION_SAVED' => 'EK-AUD-102',
            'SESSION_TERMINATED' => 'EK-AUD-103',
            'NODE_VISITED' => 'EK-AUD-200',
            'EDGE_TAKEN' => 'EK-AUD-201',
            'TERMINAL_REACHED' => 'EK-AUD-202',
            'RULE_BLOCKED_EDGE' => 'EK-AUD-300',
            'CYCLE_BREAKER_TRIGGERED' => 'EK-AUD-301',
            'UNCAUGHT_EXCEPTION' => 'EK-AUD-900',
            'AUDIT_LOG_FAILURE' => 'EK-AUD-901',
            default => 'EK-AUD-000',
        };
    }
}
