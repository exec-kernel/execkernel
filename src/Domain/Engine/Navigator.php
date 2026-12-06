<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Observability\AuditEvent;
use ExecKernel\Observability\AuditLoggerInterface;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\NullAuditLogger;
use ExecKernel\Observability\NullExecKernelLogger;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\SafeTraceAdapter;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Observability\TraceLevel;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\ForbiddenEdgePolicyException;
use ExecKernel\Exception\InvalidEdgeException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\MaxDepthExceededException;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Exception\NodeExecutionTimeExceededException;
use ExecKernel\Exception\NavigationTimeExceededException;
use ExecKernel\Exception\TemporalValidationException;
use ExecKernel\Exception\TerminalNodeTransitionException;
use ExecKernel\Exception\TransitionRateLimitExceededException;

final class Navigator
{
    private readonly StopwatchInterface $stopwatch;
    private LoggerAdapterInterface $logger;
    private TraceAdapterInterface $traceEmitter;
    private ErrorTelemetryEmitterInterface $errorTelemetryEmitter;
    private AuditLoggerInterface $auditLogger;
    private MetricsAdapterInterface $metricsCollector;
    private FlowSecurityPolicy $securityPolicy;

    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator,
        private readonly CycleBreaker $cycleBreaker,
        private readonly FlowEventsDispatcher $dispatcher,
        ?StopwatchInterface $stopwatch = null,
        ?LoggerAdapterInterface $logger = null,
        ?TraceAdapterInterface $traceEmitter = null,
        ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?AuditLoggerInterface $auditLogger = null,
        ?MetricsAdapterInterface $metricsCollector = null,
        ?FlowSecurityPolicy $securityPolicy = null,
        private readonly PerformanceBudget $performanceBudget = new PerformanceBudget(),
    ) {
        if (!$conditionEvaluator->usesDispatcher($dispatcher) || !$cycleBreaker->usesDispatcher($dispatcher)) {
            throw new \InvalidArgumentException('Runtime components must share one event dispatcher.');
        }
        $this->stopwatch = $stopwatch ?? new MonotonicStopwatch();
        $this->logger = $logger ?? new NullExecKernelLogger();
        $this->traceEmitter = SafeTraceAdapter::wrap($traceEmitter);
        $dispatcher->configureTraceSource($this->traceEmitter);
        $this->errorTelemetryEmitter = RateLimitedErrorTelemetryEmitter::wrap($errorTelemetryEmitter);
        $this->auditLogger = $auditLogger ?? new NullAuditLogger();
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
        \ExecKernel\Observability\RuntimeMetricsListener::install($dispatcher,$this->metricsCollector);
        $this->securityPolicy = $securityPolicy ?? FlowSecurityPolicy::open();
    }

    public function initializePlugins(PluginRegistry $registry): void
    {
        $registry->initializeRuntime($this->conditionEvaluator,$this->dispatcher);
    }

    public function usesDispatcher(FlowEventsDispatcher $dispatcher): bool
    {
        return $this->dispatcher === $dispatcher;
    }

    public function setSecurityPolicy(FlowSecurityPolicy $policy): void
    {
        $this->securityPolicy = $policy;
    }

    public function securityPolicy(): FlowSecurityPolicy
    {
        return $this->securityPolicy;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function lastConditionEvaluationTrace(): array
    {
        return $this->conditionEvaluator->lastEvaluationTrace();
    }

    public function cloneForReplay(?FlowEventsDispatcher $dispatcher = null): self
    {
        if ($dispatcher !== null) {
            throw new \InvalidArgumentException('Replay must own its isolated dispatcher.');
        }
        $dispatcher = new FlowEventsDispatcher();

        return new self(
            $this->conditionEvaluator->cloneForReplay($dispatcher),
            $this->cycleBreaker->cloneForReplay($dispatcher),
            $dispatcher,
            new NullStopwatch(),
            securityPolicy: $this->securityPolicy,
            performanceBudget: $this->performanceBudget,
        );
    }

    public function assertSessionIsActive(SessionState $state, ?string $sessionId, int $timestamp, bool $emitEvents = true): void
    {
        $this->conditionEvaluator->assertSessionIsActive($state, $sessionId, $timestamp, $emitEvents);
    }

    /**
     * Calculate the view of outgoing edges at one timestamp, without
     * navigating, changing the state, or recording rule/cycle outcomes.
     * @return array<int, EdgeAvailability>
     */
    public function previewEdges(Graph $graph, SessionState $state, ?int $timestamp = null): array
    {
        $state->assertGraphRevision($graph);
        $timestamp = $this->resolveTimestamp($timestamp);
        $node = $graph->nodesById[$state->currentNodeId] ?? null;
        if (!$node instanceof Node || $node->isTerminal) {
            return [];
        }

        try {
            $expiration = $this->conditionEvaluator->sessionExpiration($state, $timestamp);
            $lifecycleBlock = $expiration->expired
                ? EdgeAvailability::blocked('session', 'session_expired', 'EK-TIME-002', [],
                    context: $expiration->context + ['reason' => $expiration->reason])
                : null;
        } catch (TemporalValidationException $exception) {
            $lifecycleBlock = EdgeAvailability::blocked('session', 'condition_evaluation_error', $exception->ekCode, []);
        }
        if ($lifecycleBlock !== null) {
            $states = [];
            foreach ($graph->edgesFrom[$state->currentNodeId] ?? [] as $edge) {
                $states[$edge->id] = $lifecycleBlock;
            }
            return $states;
        }

        // Direct Navigator consumers must observe the same state/context
        // budget as the engine-level view and actual navigation.
        try {
            $state = $this->prepareContextCandidate($state);
        } catch (ExecKernelException $exception) {
            $states = [];
            foreach ($graph->edgesFrom[$state->currentNodeId] ?? [] as $edge) {
                $states[$edge->id] = EdgeAvailability::blocked(
                    'navigation', 'navigation_validation_error', $exception->ekCode,
                );
            }
            return $states;
        }

        $states = [];
        foreach ($graph->edgesFrom[$state->currentNodeId] ?? [] as $edge) {
            $conditions = [];
            try {
                $this->assertNodeIntegrity($node, $state->currentNodeId, 'current');

                $policyViolation = $this->securityViolation($state, $edge->id, $timestamp);
                if ($policyViolation !== null) {
                    $reason = match (true) {
                        $policyViolation instanceof ForbiddenEdgePolicyException => 'policy_forbidden',
                        $policyViolation instanceof MaxDepthExceededException => 'max_depth_exceeded',
                        default => 'transition_rate_limited',
                    };
                    $states[$edge->id] = EdgeAvailability::blocked('policy', $reason, $policyViolation->ekCode);
                    continue;
                }

                $condition = $this->conditionEvaluator->previewEdge($graph, $edge, $state, $timestamp);
                $conditions = $condition->conditions;
                if ($condition->status === 'blocked') {
                    $states[$edge->id] = $condition;
                    continue;
                }

                $cycleViolation = $this->cycleBreaker->violation($edge->id, $state->history);
                if ($cycleViolation !== null) {
                    $states[$edge->id] = EdgeAvailability::blocked('cycle', 'cycle_blocked', $cycleViolation->ekCode, $conditions);
                    continue;
                }

                $target = $graph->nodesById[$edge->toNode] ?? null;
                if (!$target instanceof Node) {
                    throw new InvalidGraphStructureException('Target node does not exist in the graph.', ['edge_id' => $edge->id]);
                }
                $this->assertNodeIntegrity($target, $edge->toNode, 'target');
                $this->assertTerminalOutputsConsistent($graph, $target);
                if ($state->history->overflowPolicy()->isReject()
                    && (count($state->history->edges()) >= PerformanceBudget::HISTORY_MAX_LENGTH
                        || count($state->history->nodes()) >= PerformanceBudget::HISTORY_MAX_LENGTH)) {
                    $states[$edge->id] = EdgeAvailability::blocked('policy', 'history_limit_exceeded', 'EK-PERF-004', $conditions);
                    continue;
                }

                $states[$edge->id] = $condition;
            } catch (ExecKernelException $exception) {
                $states[$edge->id] = EdgeAvailability::blocked('navigation', 'navigation_validation_error', $exception->ekCode, $conditions);
            }
        }
        return $states;
    }

    /**
     * Hook order (no side-effects):
     * navigation.start → navigation.edge.validated → navigation.conditions.start
     * → navigation.condition.pass|fail → navigation.cycle.check → navigation.cycle.detected (if any)
     * → navigation.next_node.resolved → session.serialized → navigation.session.updated → navigation.end
     */
    public function navigate(
        Graph $graph,SessionState $state,int $edgeId,?Context $contextUpdates=null,
        ?string $sessionId=null,?int $timestamp=null,
    ): SessionState {
        $timestamp=$this->resolveTimestamp($timestamp);
        if ($this->dispatcher->hasOperation()) {
            return $this->navigateOperation($graph,$state,$edgeId,$contextUpdates,$sessionId,$timestamp);
        }
        [$result,$batch]=$this->dispatcher->collectOperation('navigate',$graph->graphCode,$sessionId,$timestamp,
            fn()=> $this->navigateOperation($graph,$state,$edgeId,$contextUpdates,$sessionId,$timestamp),graphVersion:$graph->graphVersion);
        $batch->publish();
        return $result;
    }

    private function navigateOperation(
        Graph $graph,
        SessionState $state,
        int $edgeId,
        ?Context $contextUpdates = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): SessionState
    {
        $timestamp = $this->resolveTimestamp($timestamp);
        $state->assertGraphRevision($graph);
        $this->assertSessionIsActive($state, $sessionId, $timestamp);
        $navigationStart = $this->stopwatch->start();
        $this->dispatcher->dispatch('navigation.start', [
            'current_node' => $state->currentNodeId,
            'selected_edge' => $edgeId,
        ], $state->flowId, $sessionId, $timestamp);

        $currentNodeId = $state->currentNodeId;
        $currentNode = $graph->nodesById[$currentNodeId] ?? null;
        if (!$currentNode instanceof Node) {
            $exception = new InvalidGraphStructureException('Current node does not exist in the graph.', [
                'node_id' => $currentNodeId,
            ]);
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        try {
            $this->assertNodeIntegrity($currentNode, $currentNodeId, 'current');
        } catch (InvalidGraphStructureException $exception) {
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        if ($currentNode->isTerminal) {
            $exception = new TerminalNodeTransitionException($currentNodeId);
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }
        $edge = $graph->edgesById[$edgeId] ?? null;
        if (!$edge instanceof Edge) {
            $exception = new InvalidEdgeException($edgeId, $currentNodeId, 'edge_not_found');
            $this->recordInvalidTransition($state->flowId, $currentNodeId, $edgeId);
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        if ($edge->fromNode !== $currentNodeId) {
            $exception = new InvalidEdgeException($edgeId, $currentNodeId, 'edge_not_in_node', [
                'from_node' => $edge->fromNode,
            ]);
            $this->recordInvalidTransition($state->flowId, $currentNodeId, $edgeId);
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        // Validate the full candidate before any condition or external rule runs.
        // The candidate keeps the pre-transition node, history and timestamps.
        $candidate = $this->prepareContextCandidate($state, $contextUpdates);
        $this->assertSecurityPolicy($state, $edgeId, $sessionId, $timestamp);

        $conditions = $graph->conditionsByEdge[$edge->id] ?? [];
        $conditionsTotal = is_countable($conditions) ? count($conditions) : 0;

        $this->emitTrace('EdgeEvaluation', [
            'flow_id' => $state->flowId,
            'edge_id' => $edge->id,
            'from' => $edge->fromNode,
            'to' => $edge->toNode,
        ], $state, $sessionId, $timestamp);

        $this->dispatcher->dispatch('navigation.edge.validated', [
            'edge' => $edge->id,
            'from_node' => $edge->fromNode,
            'to_node' => $edge->toNode,
        ], $state->flowId, $sessionId, $timestamp);

        $evaluation = $this->conditionEvaluator->evaluateEdge($graph, $edge, $candidate, $sessionId, $timestamp);
        if (!$evaluation->allowed) {
            $this->audit('RULE_BLOCKED_EDGE', $sessionId, [
                'flow_id' => $state->flowId,
                'edge_id' => $edgeId,
                'node_from' => $currentNodeId,
                'rule' => $evaluation->rule,
                'reason' => $evaluation->reason,
                'ek_code' => $evaluation->ekCode,
                'context' => $evaluation->context,
            ], $timestamp);


            $this->emitTrace('navigator.transition', [
                'flow_id' => $state->flowId,
                'edge_id' => $edge->id,
                'from' => $edge->fromNode,
                'to' => $edge->toNode,
                'conditions_total' => $conditionsTotal,
                'conditions_blocked' => 1,
                'result' => 'blocked',
                'latency_ms' => BudgetDuration::elapsed($navigationStart),
            ], $state, $sessionId, $timestamp);

            throw new ForbiddenEdgeException(
                $edgeId,
                $evaluation->rule,
                $evaluation->reason,
                $evaluation->ekCode,
                $evaluation->context,
            );
        }

        try {
            $this->cycleBreaker->assertEdgeAllowed($edgeId, $state->history, $state->flowId, $sessionId, $timestamp);
        } catch (CycleBreakerViolationException $exception) {
            $this->audit('CYCLE_BREAKER_TRIGGERED', $sessionId, [
                'flow_id' => $state->flowId,
                'edge_id' => $edgeId,
                'node_from' => $currentNodeId,
                'visited_edges' => $state->history->edges(),
            ], $timestamp);
            $this->safeLog(
                'error',
                'Cycle detected',
                [
                    'visited_edges' => $state->history->edges(),
                ],
                $exception->ekCode,
                $state->flowId,
                $sessionId,
                $currentNodeId,
                $edgeId,
                $timestamp,
            );
            $this->emitTrace('cyclebreaker.block', [
                'flow_id' => $state->flowId,
                'edge_id' => $edgeId,
                'visited_edges' => $state->history->edges(),
            ], $state, $sessionId, $timestamp);
            throw $exception;
        }

        $nextNodeId = $edge->toNode;
        $nextNode = $graph->nodesById[$nextNodeId] ?? null;
        if (!$nextNode instanceof Node) {
            $exception = new InvalidGraphStructureException('Target node does not exist in the graph.', [
                'node_id' => $nextNodeId,
                'edge_id' => $edge->id,
            ]);
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        try {
            $this->assertNodeIntegrity($nextNode, $nextNodeId, 'target');
            $this->assertTerminalOutputsConsistent($graph, $nextNode);
        } catch (InvalidGraphStructureException $exception) {
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }

        $this->dispatcher->dispatch('navigation.next_node.resolved', [
            'edge' => $edge->id,
            'next_node' => $nextNodeId,
        ], $state->flowId, $sessionId, $timestamp);

        $this->emitTrace('EdgeSelected', [
            'flow_id' => $state->flowId,
            'edge_id' => $edge->id,
            'next_node' => $nextNodeId,
        ], $state, $sessionId, $timestamp);

        $newHistory = $state->history
            ->withEdge($edgeId)
            ->withNode($nextNodeId);

        $updatedAt = $timestamp ?? $state->updatedAt;
        $lastTransitionAt = $timestamp ?? $state->lastTransitionAt;

        $nextState = new SessionState(
            $state->graphCode,
            $nextNodeId,
            $candidate->context,
            $newHistory,
            $state->createdAt,
            $updatedAt,
            $lastTransitionAt,
            $state->graphVersion,
            $state->dslVersion,
            $state->flowId,
        );

        // The final history and timestamps can increase the serialized size.
        // Reject before announcing a successful transition.
        $this->securityPolicy->assertSessionStateSize($nextState);

        $this->audit('EDGE_TAKEN', $sessionId, [
            'flow_id' => $state->flowId,
            'edge_id' => $edge->id,
            'node_from' => $edge->fromNode,
            'node_to' => $edge->toNode,
        ], $timestamp);


        $this->audit('NODE_VISITED', $sessionId, [
            'flow_id' => $state->flowId,
            'node_id' => $nextNodeId,
        ], $timestamp);

        $this->emitTrace('StateTransition', [
            'flow_id' => $state->flowId,
            'old_state' => $this->buildStateSnapshot($state),
            'new_state' => $this->buildStateSnapshot($nextState),
        ], $nextState, $sessionId, $timestamp);

        $sessionPayload = $this->serializeSession($nextState, $sessionId, $timestamp);
        $this->dispatcher->dispatch('navigation.session.updated', [
            'session' => $sessionPayload,
            'edge' => $edge->id,
            'from_node' => $edge->fromNode,
            'to_node' => $edge->toNode,
            'terminal' => $nextNode->isTerminal,
        ], $nextState->flowId, $sessionId, $timestamp);

        $payloadType = $nextNode->isTerminal ? 'terminal' : 'node';
        $navigationLatencyMs = BudgetDuration::elapsed($navigationStart);
        $this->dispatcher->dispatch('navigation.end', [
            'payload_type' => $payloadType,
            'from_node' => $edge->fromNode,
            'node' => $nextNodeId,
            'edge' => $edge->id,
            'latency_ms' => $navigationLatencyMs,
        ], $nextState->flowId, $sessionId, $timestamp);

        $this->emitTrace('navigator.transition', [
            'flow_id' => $nextState->flowId,
            'edge_id' => $edge->id,
            'from' => $edge->fromNode,
            'to' => $edge->toNode,
            'conditions_total' => $conditionsTotal,
            'conditions_blocked' => 0,
            'result' => 'passed',
            'latency_ms' => $navigationLatencyMs,
        ], $nextState, $sessionId, $timestamp);


        $this->assertNavigationBudgets(
            $navigationLatencyMs,
            $edge,
            $nextNodeId,
            $nextState->flowId,
            $sessionId,
            $timestamp,
        );

        return $nextState;
    }

    private function assertSecurityPolicy(SessionState $state, int $edgeId, ?string $sessionId, ?int $timestamp): void
    {
        $exception = $this->securityViolation($state, $edgeId, $timestamp);
        if ($exception !== null) {
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
            throw $exception;
        }
    }

    /** The same policy checks serve the view and navigation. */
    private function securityViolation(SessionState $state, int $edgeId, ?int $timestamp): ?ExecKernelException
    {
        if ($this->securityPolicy->isEdgeForbidden($edgeId)) {
            return new ForbiddenEdgePolicyException($edgeId);
        }
        $maxDepth = $this->securityPolicy->maxDepth;
        $currentDepth = count($state->history()->edges());
        if ($maxDepth !== null && $currentDepth >= $maxDepth) {
            return new MaxDepthExceededException($maxDepth, $currentDepth);
        }
        $rateLimit = $this->securityPolicy->transitionRateLimit;
        $currentTimestamp = $timestamp ?? $state->updatedAt;
        if ($rateLimit !== null && $rateLimit->isExceeded($state->lastTransitionAt, $currentTimestamp)) {
            return new TransitionRateLimitExceededException(
                $rateLimit->maxTransitions,
                $rateLimit->windowSeconds,
                $state->lastTransitionAt,
                $currentTimestamp,
            );
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSession(SessionState $state, ?string $sessionId, ?int $timestamp): array
    {
        $payload = $state->toArray();

        $this->dispatcher->dispatch('session.serialized', [
            'session' => $payload,
        ], $state->flowId, $sessionId, $timestamp);

        return $payload;
    }

    /**
     * Shared context preparation for a real choice and a provisional view.
     * Validation/merge may fail, but never changes the caller's state or clock.
     */
    public function prepareContextCandidate(SessionState $state, ?Context $updates = null): SessionState
    {
        $context = $this->applyContextPolicy($state->context);
        if ($updates !== null) {
            $context = $context->merge($this->applyContextPolicy($updates));
        }
        $candidate = $state->withContext($context);
        $this->securityPolicy->assertSessionStateSize($candidate);

        return $candidate;
    }

    private function applyContextPolicy(Context $context): Context
    {
        $policy = $this->securityPolicy->contextPolicy();

        if ($policy === null) {
            return $context;
        }

        return Context::fromArray($context->all(), $policy);
    }

    private function assertNodeIntegrity(Node $node, int $nodeId, string $context): void
    {
        if ($node->id !== $nodeId) {
            throw new InvalidGraphStructureException('Corrupted node detected.', [
                'node_id' => $nodeId,
                'actual_id' => $node->id,
                'context' => $context,
            ]);
        }
    }

    private function assertTerminalOutputsConsistent(Graph $graph, Node $node): void
    {
        if (!$node->isTerminal) {
            return;
        }

        $outputs = $graph->outputsByNode[$node->id] ?? null;
        if (!is_array($outputs)) {
            throw new InvalidGraphStructureException('Invalid output collection.', [
                'node_id' => $node->id,
            ]);
        }

        foreach ($outputs as $output) {
            if (!($output instanceof TerminalOutput)) {
                throw new InvalidGraphStructureException('Invalid terminal output associated with the terminal node.', [
                    'node_id' => $node->id,
                ]);
            }

            if ($output->nodeId !== null && $output->nodeId !== $node->id) {
                throw new InvalidGraphStructureException('Terminal output associated with the wrong node.', [
                    'node_id' => $node->id,
                    'output_node_id' => $output->nodeId,
                ]);
            }
        }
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
            $phase='diagnostic';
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

        return $metadata + $context;
    }

    private function formatTimestamp(?int $timestamp): string
    {
        $resolvedTimestamp = $timestamp ?? $this->resolveTimestamp(null);
        $dateTime = (new DateTimeImmutable('@' . $resolvedTimestamp))->setTimezone(new DateTimeZone('UTC'));

        return $dateTime->format(DATE_ATOM);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStateSnapshot(SessionState $state): array
    {
        $snapshot = [
            'node_id' => $state->currentNodeId,
            'edges' => $state->history->edges(),
        ];


        return $snapshot;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitTrace(
        string $event,
        array $payload,
        SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        if (!$this->traceEmitter->shouldEmit($event)) {
            return;
        }

        $identity=$this->dispatcher->traceIdentity();

        $resolvedTimestamp = $timestamp ?? $state->updatedAt;

        $trace = [
            'ts' => $this->formatTraceTimestamp($resolvedTimestamp),
            'session_id' => $sessionId,
            'event' => $event,
            'payload' => $payload,
        ];

        $this->safeTrace($trace+$identity);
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

    private function emitErrorTelemetry(
        ExecKernelException $exception,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        $event = ErrorTelemetryEventBuilder::build(
            $exception->ekCode,
            $exception->getMessage(),
            $exception->context,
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

        return $this->resolveSystemNow();
    }

    public function resolveTimestamp(?int $timestamp): int
    {
        return $this->conditionEvaluator->resolveTimestamp($timestamp);
    }

    private function resolveSystemNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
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

    private function recordInvalidTransition(?int $flowId, int $nodeId, int $edgeId): void
    {
        $this->recordCounter(RuntimeMetricNames::INVALID_TRANSITIONS, [
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'edge_id' => $edgeId,
        ]);
    }

    private function recordCounter(string $metricName, array $labels, int $amount = 1): void
    {
        $projection=$this->dispatcher->metricProjection($this->metricsCollector);
        if ($projection===null) { return; }
        $this->dispatcher->observe('metric','diagnostic',$labels+['metric_name'=>$metricName,'metric_value'=>$amount],
            fn(array $p)=>$projection->measure($metricName,$amount,$p,false));
    }


    private function assertNavigationBudgets(
        mixed $navigationLatencyMs,
        Edge $edge,
        int $nodeId,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        if (!is_float($navigationLatencyMs) && !is_int($navigationLatencyMs)) {
            return;
        }

        if ($this->performanceBudget->operationMaxMs !== null && $navigationLatencyMs > $this->performanceBudget->operationMaxMs) {
            $exception = new NodeExecutionTimeExceededException(
                (float) $navigationLatencyMs,
                $this->performanceBudget->operationMaxMs,
                $edge->id,
                $nodeId,
            );
            $this->safeLog(
                'warning',
                'Node execution exceeded performance budget',
                [
                    'duration_ms' => $navigationLatencyMs,
                    'max_ms' => $this->performanceBudget->operationMaxMs,
                ],
                $exception->ekCode,
                $flowId,
                $sessionId,
                $nodeId,
                $edge->id,
                $timestamp,
            );
            $this->emitErrorTelemetry($exception, $flowId, $sessionId, $timestamp);
            throw $exception;
        }

        if ($this->performanceBudget->navigationMaxMs !== null && $navigationLatencyMs > $this->performanceBudget->navigationMaxMs) {
            $exception = new NavigationTimeExceededException(
                (float) $navigationLatencyMs,
                $this->performanceBudget->navigationMaxMs,
                $edge->id,
                $nodeId,
            );
            $this->safeLog(
                'warning',
                'Navigation exceeded resilience budget',
                [
                    'duration_ms' => $navigationLatencyMs,
                    'max_ms' => $this->performanceBudget->navigationMaxMs,
                ],
                $exception->ekCode,
                $flowId,
                $sessionId,
                $nodeId,
                $edge->id,
                $timestamp,
            );
            $this->emitErrorTelemetry($exception, $flowId, $sessionId, $timestamp);
            throw $exception;
        }
    }

}
