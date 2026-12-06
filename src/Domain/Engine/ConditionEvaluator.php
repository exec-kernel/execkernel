<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Engine\Rules\ContextValueRule;
use ExecKernel\Domain\Engine\Rules\CustomRule;
use ExecKernel\Domain\Engine\Rules\AbsoluteDateRule;
use ExecKernel\Domain\Engine\Rules\DateRangeRule;
use ExecKernel\Domain\Engine\Rules\DateAfterRule;
use ExecKernel\Domain\Engine\Rules\DateBeforeRule;
use ExecKernel\Domain\Engine\Rules\DateEqualsRule;
use ExecKernel\Domain\Engine\Rules\CronRule;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreaker;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreakerConfig;
use ExecKernel\Domain\Engine\Rules\SelectedEdgeRule;
use ExecKernel\Domain\Engine\Rules\SessionAgeRule;
use ExecKernel\Domain\Engine\Rules\TimeConditionRule;
use ExecKernel\Domain\Engine\Rules\TimeRangeRule;
use ExecKernel\Domain\Engine\Rules\TimeWindowRule;
use ExecKernel\Domain\Engine\Rules\VisitedNodeRule;
use ExecKernel\Domain\Engine\Rules\WeekdayRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionExpirationResult;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\NullExecKernelLogger;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\SafeTraceAdapter;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Exception\TemporalValidationException;
use ExecKernel\Exception\UnknownRuleTypeException;
use ExecKernel\Exception\RuleEvaluationTimeoutException;
use ExecKernel\Exception\UserRuleTooSlowException;

final class ConditionEvaluator
{
    private const DEFAULT_RULE_TYPES = \ExecKernel\Domain\Engine\Rules\RuleParameterContract::TYPES;

    /** @var array<string, string> */
    private array $customRules;

    private FlowEventsDispatcher $dispatcher;

    private readonly StopwatchInterface $stopwatch;

    private readonly SessionExpirationPolicy $sessionExpirationPolicy;

    /** @var array<string, RuleInterface> */
    private array $rules = [];

    private readonly DateTimeEvaluator $dateTimeEvaluator;
    private readonly TimeProvider $timeProvider;
    private LoggerAdapterInterface $logger;
    private TraceAdapterInterface $traceEmitter;
    private ErrorTelemetryEmitterInterface $errorTelemetryEmitter;
    private MetricsAdapterInterface $metricsCollector;
    private RuleCircuitBreaker $ruleCircuitBreaker;
    private ?SandboxDriverInterface $sandboxDriver;
    /** @var array<int, array<string, mixed>> */
    private array $lastEvaluationTrace = [];
    private ?int $lastEvaluationEdgeId = null;

    /**
     * @param array<string, string> $customRules
     */
    public function __construct(
        array $customRules,
        FlowEventsDispatcher $dispatcher,
        TimeProvider $timeProvider,
        ?DateTimeEvaluator $dateTimeEvaluator = null,
        ?StopwatchInterface $stopwatch = null,
        ?int $sessionTtlSeconds = 86_400,
        ?SessionExpirationPolicy $sessionExpirationPolicy = null,
        ?LoggerAdapterInterface $logger = null,
        ?TraceAdapterInterface $traceEmitter = null,
        ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?MetricsAdapterInterface $metricsCollector = null,
        ?RuleCircuitBreaker $ruleCircuitBreaker = null,
        ?SandboxDriverInterface $sandboxDriver = null,
        private readonly PerformanceBudget $performanceBudget = new PerformanceBudget(),
    )
    {
        foreach ($customRules as $name => $rule) {
            if (!is_string($name) || $name === '' || !is_string($rule) || $rule === '') {
                throw new InvalidRuleFormatException('Registro de custom_rule inválido.', [
                    'rule' => $name,
                ]);
            }
        }

        $this->customRules = $customRules;
        $this->dispatcher = $dispatcher;
        $this->dateTimeEvaluator = $dateTimeEvaluator ?? new DateTimeEvaluator();
        $this->timeProvider = $timeProvider;
        $this->stopwatch = $stopwatch ?? new MonotonicStopwatch();
        $this->sessionExpirationPolicy = $sessionExpirationPolicy
            ?? new SessionExpirationPolicy($sessionTtlSeconds);
        $this->logger = $logger ?? new NullExecKernelLogger();
        $this->traceEmitter = SafeTraceAdapter::wrap($traceEmitter);
        $dispatcher->configureTraceSource($this->traceEmitter);
        $this->errorTelemetryEmitter = RateLimitedErrorTelemetryEmitter::wrap($errorTelemetryEmitter);
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
        \ExecKernel\Observability\RuntimeMetricsListener::install($dispatcher,$this->metricsCollector);
        $this->ruleCircuitBreaker = $ruleCircuitBreaker
            ?? new RuleCircuitBreaker(new RuleCircuitBreakerConfig(3, 60_000));
        $this->sandboxDriver = $sandboxDriver;

        $this->registerDefaultRules();
    }

    public function usesDispatcher(FlowEventsDispatcher $dispatcher): bool
    {
        return $this->dispatcher === $dispatcher;
    }

    public function evaluateEdge(
        Graph $graph, Edge $edge, SessionState $state,
        ?string $sessionId = null, ?int $timestamp = null,
    ): ConditionEvaluationResult {
        $timestamp = $this->resolveTimestamp($timestamp);
        if ($this->dispatcher->hasOperation()) {
            return $this->evaluateEdgeOperation($graph,$edge,$state,$sessionId,$timestamp);
        }
        [$result,$batch] = $this->dispatcher->collectOperation('evaluate',$graph->graphCode,$sessionId,$timestamp,
            fn()=> $this->evaluateEdgeOperation($graph,$edge,$state,$sessionId,$timestamp),graphVersion:$graph->graphVersion);
        $batch->publish();
        return $result;
    }

    private function evaluateEdgeOperation(
        Graph $graph,
        Edge $edge,
        SessionState $state,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): ConditionEvaluationResult
    {
        $state->assertGraphRevision($graph);
        $timestamp = $this->resolveTimestamp($timestamp);
        $this->lastEvaluationTrace = [];
        $this->lastEvaluationEdgeId = $edge->id;
        $this->assertSessionIsActive($state, $sessionId, $timestamp);
        // Hook points (no logging): navigation.conditions.start → navigation.condition.pass|fail.
        $conditions = $graph->conditionsByEdge[$edge->id] ?? [];
        $this->dispatcher->dispatch('navigation.conditions.start', [
            'edge' => $edge->id,
            'conditions_total'=>count($conditions),
        ], $state->flowId, $sessionId, $timestamp);

        $now = $this->resolveNow($timestamp);

        $this->assertConditionContracts($conditions, $edge->id, $state->flowId, $sessionId, $timestamp);

        $blockedResult = null;
        foreach (array_values($conditions) as $ruleIndex => $condition) {
            $conditionStart = $this->stopwatch->start();
            if (!$condition instanceof Condition) {
                throw new InvalidRuleFormatException('Condición inválida en el edge.', [
                    'edge_id' => $edge->id,
                ]);
            }

            $rule = $condition->rule;
            $params = $condition->params;

            if ($rule === 'custom_rule') {
                $params = array_merge($params, [
                    'sandbox_context' => $this->buildSandboxContext($graph, $edge, $state),
                ]);
            }

            $conditionActual = $this->resolveConditionActual($rule, $params, $state);
            $this->emitTrace('ConditionCheck', [
                'flow_id' => $state->flowId,
                'edge_id' => $edge->id,
                'rule' => $rule,
                'input' => $params,
                'actual' => $conditionActual,
            ], $state, $sessionId, $timestamp);

            $this->assertRuleCircuitAllows($rule, $params, $state, $timestamp);

            try {
                $result = $this->getRule($rule)->evaluate($params, $edge, $state, $now);
            } catch (ExecKernelException $exception) {
                $durationMs = BudgetDuration::elapsed($conditionStart);
                $this->enforceRulePerformanceBudget(
                    $rule,
                    $params,
                    $edge,
                    $state,
                    $sessionId,
                    $timestamp,
                    $durationMs,
                );
                $this->recordRuleCircuitFailure($rule, $params, $state, $timestamp);
                throw $exception;
            } catch (\Throwable $exception) {
                $durationMs = BudgetDuration::elapsed($conditionStart);
                $this->enforceRulePerformanceBudget(
                    $rule,
                    $params,
                    $edge,
                    $state,
                    $sessionId,
                    $timestamp,
                    $durationMs,
                );
                $this->recordRuleCircuitFailure($rule, $params, $state, $timestamp);
                throw $exception;
            }
            $durationMs = BudgetDuration::elapsed($conditionStart);
            if (is_float($durationMs) || is_int($durationMs)) {
                $this->recordHistogram(RuntimeMetricNames::CONDITION_EVAL_TIME, (float) $durationMs, [
                    'flow_id' => $state->flowId,
                    'edge_id' => $edge->id,
                    'rule_type' => $rule,
                ]);
            }

            $this->enforceRulePerformanceBudget(
                $rule,
                $params,
                $edge,
                $state,
                $sessionId,
                $timestamp,
                $durationMs,
            );

            $this->recordRuleCircuitSuccess($rule, $params);

            $this->dispatchTemporalObservation(
                $graph, $edge, $state, $ruleIndex, $rule, $params, $result, $now, $sessionId, $timestamp,
            );

            if (!$result->allowed) {
                $this->recordEvaluationTrace(
                    $edge,
                    $result->rule ?? $rule,
                    false,
                    $params,
                    $conditionActual,
                    $result->reason,
                    $result->ekCode,
                    $result->context,
                    $durationMs,
                );
                $this->dispatcher->dispatch('navigation.condition.fail', [
                    'session' => $state->toArray(),
                    'node_id' => $state->currentNodeId,
                    'edge' => $edge->id,
                    'edge_id' => $edge->id,
                    'rule' => $result->rule,
                    'input' => $params,
                    'actual' => $conditionActual,
                    'result' => false,
                    'reason' => $result->reason,
                    'ek_code' => $result->ekCode,
                    'context' => $result->context,
                    'duration_ms' => $durationMs,
                ], $state->flowId, $sessionId, $timestamp);
                $this->safeLog(
                    'warning',
                    'Condition blocked edge',
                    [
                        'rule_type' => $result->rule,
                        'rule_params' => $params,
                        'reason' => $result->reason,
                    ],
                    $result->ekCode,
                    $state->flowId,
                    $sessionId,
                    null,
                    $edge->id,
                    $timestamp,
                );
                $this->emitConditionTelemetry(
                    $edge->id,
                    $result->ekCode,
                    $result->reason,
                    $result->rule,
                    $state->flowId,
                    $sessionId,
                    $timestamp,
                );

                $this->emitConditionEvaluateTrace(
                    $state,
                    $sessionId,
                    $timestamp,
                    $edge->id,
                    $rule,
                    false,
                    $result->reason,
                    $conditionActual,
                    $params,
                );
                $this->emitTrace('ConditionResult', [
                    'flow_id' => $state->flowId,
                    'edge_id' => $edge->id,
                    'result' => false,
                ], $state, $sessionId, $timestamp);
                $blockedResult = $result;
                break;
            }

            $this->recordEvaluationTrace(
                $edge,
                $rule,
                true,
                $params,
                $conditionActual,
                null,
                null,
                $result->context,
                $durationMs,
            );
            $this->dispatcher->dispatch('navigation.condition.pass', [
                'node_id' => $state->currentNodeId,
                'edge' => $edge->id,
                'edge_id' => $edge->id,
                'rule' => $rule,
                'input' => $params,
                'actual' => $conditionActual,
                'result' => true,
                'reason' => null,
                'ek_code' => null,
                'duration_ms' => $durationMs,
            ], $state->flowId, $sessionId, $timestamp);

            $this->emitConditionEvaluateTrace(
                $state,
                $sessionId,
                $timestamp,
                $edge->id,
                $rule,
                true,
                null,
                $conditionActual,
                $params,
            );
            $this->emitTrace('ConditionResult', [
                'flow_id' => $state->flowId,
                'edge_id' => $edge->id,
                'result' => true,
            ], $state, $sessionId, $timestamp);
        }

        if ($blockedResult !== null) {
            return $blockedResult;
        }

        return ConditionEvaluationResult::allowed();
    }

    /**
     * Read-only evaluation of the same built-in rules used by evaluateEdge.
     * Do not execute sandbox/plugin code or use the instrumented evaluation
     * path, which changes traces, counters and circuit breaker state.
     */
    public function previewEdge(
        Graph $graph,
        Edge $edge,
        SessionState $state,
        ?int $timestamp = null,
    ): EdgeAvailability {
        $state->assertGraphRevision($graph);
        $timestamp = $this->resolveTimestamp($timestamp);
        $traces = [];
        $pending = false;
        try {
            $conditions = $graph->conditionsByEdge[$edge->id] ?? [];
            $now = $this->resolveNow($timestamp);
            $expiration = $this->sessionExpirationPolicy->evaluate($state, $now);
            if ($expiration->expired) {
                return EdgeAvailability::blocked('session', 'session_expired', 'EK-TIME-002', [], context: $expiration->context + ['reason' => $expiration->reason]);
            }
            $this->assertConditionContracts($conditions, $edge->id, $state->flowId, null, $timestamp, false);

            foreach ($conditions as $condition) {
                if (!$condition instanceof Condition) {
                    throw new InvalidRuleFormatException('Condición inválida en el edge.', ['edge_id' => $edge->id]);
                }
                // The registry cannot replace built-ins. Unknown rule types
                // are errors; registered external rules are deferred.
                $rule = $this->getRule($condition->rule);
                if ($condition->rule === 'custom_rule' || !in_array($condition->rule, self::DEFAULT_RULE_TYPES, true)) {
                    if ($this->shouldApplyRuleCircuit($condition->rule)) {
                        $violation = $this->ruleCircuitViolation($condition->rule, $condition->params, $state, $timestamp);
                        if ($violation !== null) {
                            return EdgeAvailability::blocked('condition', 'rule_circuit_open', $violation->ekCode,
                                $traces, $condition->rule);
                        }
                    }
                    $pending = true;
                    $traces[] = ['rule' => $condition->rule, 'result' => 'pending'];
                    continue;
                }

                $result = $rule->evaluate($condition->params, $edge, $state, $now);
                if (!$result->allowed) {
                    $reason = $result->reason ?? 'condition_blocked';
                    $traces[] = [
                        'rule' => $result->rule ?? $condition->rule,
                        'result' => 'fail',
                        'reason' => $reason,
                        'ek_code' => $result->ekCode,
                        'context' => $result->context,
                    ];
                    return EdgeAvailability::blocked('condition', $reason, $result->ekCode,
                        $traces, $result->rule ?? $condition->rule, $result->context);
                }
                $traces[] = ['rule' => $condition->rule, 'result' => 'pass'];
            }

            return $pending ? EdgeAvailability::pending($traces) : EdgeAvailability::available($traces);
        } catch (ExecKernelException $exception) {
            return EdgeAvailability::blocked('condition', 'condition_evaluation_error', $exception->ekCode, $traces);
        } catch (\TypeError|\ValueError) {
            return EdgeAvailability::blocked('condition', 'condition_evaluation_error', null, $traces);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function lastEvaluationTrace(): array
    {
        return $this->lastEvaluationTrace;
    }

    public function lastEvaluationEdgeId(): ?int
    {
        return $this->lastEvaluationEdgeId;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|mixed $actual
     */
    private function emitConditionEvaluateTrace(
        SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
        int $edgeId,
        string $rule,
        bool $result,
        ?string $reason,
        mixed $actual,
        array $params,
    ): void {
        $this->emitTrace('condition.evaluate', [
            'flow_id' => $state->flowId,
            'edge_id' => $edgeId,
            'rule' => $rule,
            'result' => $result,
            'reason' => $reason,
            'input' => $params,
            'actual' => $actual,
        ], $state, $sessionId, $timestamp);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $context
     * @param array<string, mixed>|mixed $actual
     */
    private function recordEvaluationTrace(
        Edge $edge,
        string $rule,
        bool $result,
        array $params,
        mixed $actual,
        ?string $reason,
        ?string $ekCode,
        array $context,
        mixed $durationMs,
    ): void {
        $duration = (is_float($durationMs) || is_int($durationMs)) ? (float) $durationMs : null;

        $details = [
            'input' => $params,
            'actual' => $actual,
            'reason' => $reason,
            'ek_code' => $ekCode,
            'context' => $context,
        ];

        if ($duration !== null) {
            $details['duration_ms'] = $duration;
        }

        $this->lastEvaluationTrace[] = [
            'edge_id' => $edge->id,
            'rule' => $rule,
            'result' => $result,
            'details' => $details,
        ];
    }

    /**
     * @return array{node_metadata: array<string, array<string, mixed>>, edge_labels: array<string, array<string, mixed>>}
     */
    private function buildSandboxContext(Graph $graph, Edge $edge, SessionState $state): array
    {
        $nodeMetadata = $graph->metadataByNode[$state->currentNodeId] ?? [];
        $edgeLabels = $graph->labelsByEdge[$edge->id] ?? [];

        return [
            'node_metadata' => $this->formatMetadataByLang($nodeMetadata),
            'edge_labels' => $this->formatLabelsByLang($edgeLabels),
        ];
    }

    /**
     * @param array<string, Metadata> $metadataByLang
     * @return array<string, array<string, mixed>>
     */
    private function formatMetadataByLang(array $metadataByLang): array
    {
        $payload = [];

        foreach ($metadataByLang as $lang => $metadata) {
            $payload[$lang] = [
                'title' => $metadata->title,
                'subtitle' => $metadata->subtitle,
                'description' => $metadata->description,
                'extras' => $metadata->extras,
            ];
        }

        return $payload;
    }

    /**
     * @param array<string, EdgeLabel> $labelsByLang
     * @return array<string, array<string, mixed>>
     */
    private function formatLabelsByLang(array $labelsByLang): array
    {
        $payload = [];

        foreach ($labelsByLang as $lang => $label) {
            $payload[$lang] = [
                'text' => $label->text,
                'description' => $label->description,
                'extras' => $label->extras,
            ];
        }

        return $payload;
    }

    private function registerDefaultRules(): void
    {
        $this->rules = [];

        foreach ([
            new VisitedNodeRule(),
            new SelectedEdgeRule(),
            new ContextValueRule(),
            new CustomRule($this->customRules, $this->sandboxDriver),
            new TimeWindowRule($this->dateTimeEvaluator),
            new SessionAgeRule($this->dateTimeEvaluator),
            new DateEqualsRule($this->dateTimeEvaluator),
            new DateBeforeRule($this->dateTimeEvaluator),
            new DateAfterRule($this->dateTimeEvaluator),
            new DateRangeRule($this->dateTimeEvaluator),
            new TimeRangeRule($this->dateTimeEvaluator),
            new WeekdayRule($this->dateTimeEvaluator),
            new AbsoluteDateRule($this->dateTimeEvaluator),
            new CronRule($this->dateTimeEvaluator),
            new TimeConditionRule($this->dateTimeEvaluator),
        ] as $rule) {
            $ruleType = $rule->getType();
            if ($ruleType === '' || !in_array($ruleType, self::DEFAULT_RULE_TYPES, true)) {
                throw new InvalidRuleFormatException('Tipo de regla no registrado.', [
                    'rule' => $ruleType,
                ]);
            }

            if (array_key_exists($ruleType, $this->rules)) {
                throw new InvalidRuleFormatException('Tipo de regla duplicado.', [
                    'rule' => $ruleType,
                ]);
            }

            $this->rules[$ruleType] = $rule;
        }
    }

    public function registerRule(RuleInterface $rule): void
    {
        if ($this->dispatcher->hasOperation()) {
            throw new \LogicException('Cannot register rules during runtime.');
        }
        $ruleType = $rule->getType();
        if (trim($ruleType)==='' || trim($ruleType)!==$ruleType) {
            throw new InvalidRuleFormatException('Tipo de regla inválido.', [
                'rule' => $ruleType,
            ]);
        }

        if (array_key_exists($ruleType, $this->rules)) {
            throw new InvalidRuleFormatException('Regla duplicada.', [
                'rule' => $ruleType,
            ]);
        }

        $this->rules[$ruleType] = $rule;
    }

    /**
     * @param array<int, RuleInterface> $rules
     */
    public function registerRules(array $rules): void
    {
        $this->registerRulesTransaction(function () use ($rules): void {
            foreach ($rules as $rule) {
                if (!$rule instanceof RuleInterface) {
                    throw new InvalidRuleFormatException('Registro de regla inválido.');
                }
                $this->registerRule($rule);
            }
        });
    }

    public function registerRulesTransaction(callable $register): void
    {
        $before=$this->rules;
        try {
            $register();
        } catch (\Throwable $failure) {
            $this->rules=$before;
            throw $failure;
        }
    }

    /** @internal The caller supplies a fresh, private replay dispatcher. */
    public function cloneForReplay(FlowEventsDispatcher $dispatcher): self
    {
        // Recreate built-in rules and transient circuit state. Never copy
        // registered rule objects, handlers, sandbox or live observation sinks.
        $clock = new class implements TimeProvider {
            public function now(): DateTimeImmutable
            {
                throw new \LogicException('Replay requires an explicit evaluation timestamp.');
            }
        };
        return new self(
            [],
            $dispatcher,
            $clock,
            $this->dateTimeEvaluator,
            new NullStopwatch(),
            sessionExpirationPolicy: $this->sessionExpirationPolicy,
            performanceBudget: $this->performanceBudget,
        );
    }

    private function getRule(string $ruleType): RuleInterface
    {
        if (!array_key_exists($ruleType, $this->rules)) {
            throw new UnknownRuleTypeException($ruleType);
        }

        return $this->rules[$ruleType];
    }

    private function resolveNow(?int $timestamp): ?DateTimeImmutable
    {
        return $this->dateTimeEvaluator->toDateTime($timestamp ?? $this->timeProvider->now());
    }

    /**
     * Resuelve el timestamp de evaluación usando el TimeProvider inyectado.
     */
    public function resolveTimestamp(?int $timestamp): int
    {
        if ($timestamp !== null) {
            return $timestamp;
        }

        return $this->timeProvider->now()->getTimestamp();
    }

    /**
     * @param array<int, Condition> $conditions
     */
    private function assertConditionContracts(
        array $conditions,
        int $edgeId,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
        bool $emitEvents = true,
    ): void {
        foreach ($conditions as $condition) {
            if (!$condition instanceof Condition) {
                throw new InvalidRuleFormatException('Condición inválida en el edge.', ['edge_id'=>$edgeId]);
            }
            $registeredRule = $this->getRule($condition->rule); // registration, never execution
            try {
                \ExecKernel\Domain\Engine\Rules\RuleParameterContract::validate(
                    $condition->rule, $condition->params, $this->dateTimeEvaluator,
                );
                if ($registeredRule instanceof CustomRule) {
                    $registeredRule->assertHandlerRegistered($condition->params['handler']);
                }
            } catch (TemporalValidationException $exception) {
                if ($emitEvents) {
                    $this->dispatcher->dispatch('navigation.conditions.invalid',[
                        'edge'=>$edgeId,'ek_code'=>$exception->ekCode,'rule'=>$condition->rule,
                        'reason'=>$exception->context['reason'] ?? 'temporal_validation_failed',
                    ],$flowId,$sessionId,$timestamp);
                }
                throw $exception;
            }
        }
    }

    public function sessionExpiration(SessionState $state, int $timestamp): SessionExpirationResult
    {
        return $this->sessionExpirationPolicy->evaluate($state, $this->resolveNow($timestamp));
    }

    public function assertSessionIsActive(
        SessionState $state,
        ?string $sessionId,
        int $timestamp,
        bool $emitEvents = true,
    ): void {
        if ($emitEvents && !$this->dispatcher->hasOperation()) {
            [, $batch] = $this->dispatcher->collectOperation(
                'session_check', $state->graphCode, $sessionId, $timestamp,
                fn() => $this->assertSessionIsActive($state,$sessionId,$timestamp,true),
                graphVersion:$state->graphVersion,
            );
            $batch->publish();
            return;
        }
        $now = $this->resolveNow($timestamp);
        $expiration = $this->sessionExpirationPolicy->evaluate($state, $now);
        if (!$expiration->expired) {
            return;
        }

        if ($emitEvents) {
            $payload = $this->buildSessionExpiredPayload($state, $expiration, $now);
            $this->dispatcher->dispatch('runtime.session_expired', $payload, $state->flowId, $sessionId, $timestamp);
        }

        $context = $expiration->context;
        $age = is_int($context['session_age'] ?? null) ? $context['session_age'] : null;
        $ttl = is_int($context['ttl'] ?? null) ? $context['ttl'] : null;
        $idleAge = is_int($context['idle_age'] ?? null) ? $context['idle_age'] : null;
        $idleTtl = is_int($context['idle_ttl'] ?? null) ? $context['idle_ttl'] : null;
        $hardExpiration = is_int($context['hard_expiration'] ?? null) ? $context['hard_expiration'] : null;

        $exception = new SessionExpiredException(
            $state->createdAt,
            $age,
            $ttl,
            $expiration->reason,
            $idleAge,
            $idleTtl,
            $hardExpiration,
        );
        if ($emitEvents) {
            $this->emitErrorTelemetry($exception, $state->flowId, $sessionId, $timestamp);
        }
        throw $exception;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSessionExpiredPayload(
        SessionState $state,
        SessionExpirationResult $expiration,
        DateTimeImmutable $now,
    ): array {
        $context = $expiration->context;
        $reason = $expiration->reason ?? 'ttl';
        $sessionAge = $context['session_age'] ?? null;
        $sessionTtl = $context['ttl'] ?? null;
        return [
            'ek_code' => 'EK-TIME-002',
            'reason' => $reason,
            'graph_code' => $state->graphCode,
            'graph_version' => $state->graphVersion,
            'node_id' => $state->currentNodeId,
            'created_at' => $state->createdAt,
            'last_activity_at' => $state->updatedAt,
            'session_age' => $sessionAge,
            'session_ttl' => $sessionTtl,
            'idle_age' => $context['idle_age'] ?? null,
            'idle_ttl' => $context['idle_ttl'] ?? null,
            'hard_expiration' => $context['hard_expiration'] ?? null,
            'observed_at' => $now->getTimestamp(),
            'occurred_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
        ];
    }

    /**
     * A completed temporal predicate evaluation, not a scheduler tick,
     * opening/closing boundary, successful edge traversal or task dispatch.
     */
    private function dispatchTemporalObservation(
        Graph $graph, Edge $edge, SessionState $state, int $ruleIndex,
        string $rule, array $params, ConditionEvaluationResult $result,
        ?DateTimeImmutable $now, ?string $sessionId, int $timestamp,
    ): void {
        if ($now===null || $this->resolveTimeRuleType($rule)===null) {
            return;
        }
        $this->dispatcher->dispatch('runtime.temporal.rule_evaluated',[
            'graph_version'=>$graph->graphVersion,
            'node_id'=>$state->currentNodeId,
            'edge_id'=>$edge->id,
            'rule_index'=>$ruleIndex,
            'rule'=>$rule,
            'params'=>$params,
            'window_id'=>$rule==='time_window' ? ($params['window_id'] ?? null) : null,
            'allowed'=>$result->allowed,
            'reason'=>$result->reason,
            'ek_code'=>$result->ekCode,
            'evaluation_timezone'=>$now->getTimezone()->getName(),
            'local_time'=>$now->format('Y-m-d\\TH:i:sP'),
            'occurred_at'=>$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            'context_scope'=>'candidate',
        ],$state->flowId,$sessionId,$timestamp);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveStringParam(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function enforceRulePerformanceBudget(
        string $rule,
        array $params,
        Edge $edge,
        SessionState $state,
        ?string $sessionId,
        ?int $timestamp,
        mixed $durationMs,
    ): void {
        if (!is_float($durationMs) && !is_int($durationMs)) {
            return;
        }

        $duration = (float) $durationMs;

        if ($this->performanceBudget->ruleMaxMs !== null && $duration > $this->performanceBudget->ruleMaxMs) {
            $exception = new RuleEvaluationTimeoutException(
                $duration,
                $this->performanceBudget->ruleMaxMs,
                $rule,
                $edge->id,
            );

            $this->safeLog(
                'warning',
                'Rule evaluation exceeded resilience budget',
                [
                    'duration_ms' => $duration,
                    'max_ms' => $this->performanceBudget->ruleMaxMs,
                    'rule_type' => $rule,
                ],
                $exception->ekCode,
                $state->flowId,
                $sessionId,
                null,
                $edge->id,
                $timestamp,
            );

            $this->emitErrorTelemetryException($exception, $state->flowId, $sessionId, $timestamp);
            $this->recordRuleCircuitFailure($rule, $params, $state, $timestamp);
            throw $exception;
        }

        if ($rule === 'custom_rule' && $this->performanceBudget->customRuleMaxMs !== null
            && $duration > $this->performanceBudget->customRuleMaxMs) {
            $handler = $this->resolveStringParam($params, 'handler');
            $exception = new UserRuleTooSlowException(
                $duration,
                $this->performanceBudget->customRuleMaxMs,
                $handler,
                $edge->id,
            );

            $this->safeLog(
                'warning',
                'Custom rule exceeded performance budget',
                [
                    'duration_ms' => $duration,
                    'max_ms' => $this->performanceBudget->customRuleMaxMs,
                    'handler' => $handler,
                ],
                $exception->ekCode,
                $state->flowId,
                $sessionId,
                null,
                $edge->id,
                $timestamp,
            );

            $this->emitErrorTelemetryException($exception, $state->flowId, $sessionId, $timestamp);
            $this->recordRuleCircuitFailure($rule, $params, $state, $timestamp);
            throw $exception;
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
        $dateTime = $timestamp === null
            ? $this->timeProvider->now()
            : (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));

        return $dateTime->format(DATE_ATOM);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveConditionActual(string $rule, array $params, SessionState $state): mixed
    {
        return match ($rule) {
            'context_value' => $this->resolveContextValueActual($params, $state),
            'visited_node' => $this->resolveVisitedNodeActual($params, $state),
            'selected_edge' => $this->resolveSelectedEdgeActual($params, $state),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveContextValueActual(array $params, SessionState $state): mixed
    {
        $key = $params['key'] ?? null;
        if (!is_string($key) || $key === '') {
            return null;
        }

        return $state->context->get($key);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveVisitedNodeActual(array $params, SessionState $state): ?bool
    {
        $nodeId = $params['node_id'] ?? $params['nodeId'] ?? null;
        if (!is_int($nodeId)) {
            return null;
        }

        return $state->history->hasNode($nodeId);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveSelectedEdgeActual(array $params, SessionState $state): ?bool
    {
        $edgeId = $params['edge_id'] ?? $params['edgeId'] ?? null;
        if (!is_int($edgeId)) {
            return null;
        }

        return $state->history->hasEdge($edgeId);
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

    private function emitConditionTelemetry(
        int $edgeId,
        ?string $ekCode,
        ?string $reason,
        ?string $rule,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        $context = [
            'edge_id' => $edgeId,
        ];

        if ($rule !== null) {
            $context['rule'] = $rule;
        }

        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        $event = ErrorTelemetryEventBuilder::build(
            $ekCode ?? 'EK-RULE-003',
            'Condition blocked edge',
            $context,
            $flowId,
            $sessionId,
            $timestamp,
            traceAdapter:$this->dispatcher->hasOperation()?null:$this->traceEmitter,
        );

        $this->safeErrorTelemetry($event);
    }

    private function emitErrorTelemetry(
        SessionExpiredException $exception,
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

    private function emitErrorTelemetryException(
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


    private function recordHistogram(string $metricName, float $value, array $labels): void
    {
        $projection=$this->dispatcher->metricProjection($this->metricsCollector);
        if ($projection===null) { return; }
        $this->dispatcher->observe('metric','diagnostic',$labels+['metric_name'=>$metricName,'metric_value'=>$value],
            fn(array $p)=>$projection->measure($metricName,$value,$p,true));
    }

    private function resolveTimeRuleType(string $rule): ?string
    {
        return match ($rule) {
            'time_window','time_range'=>'window','session_age'=>'age','weekday'=>'weekday',
            'absolute','date_equals','date_before','date_after','date_range','time','cron'=>'absolute',
            default=>null,
        };
    }


    private function ruleCircuitViolation(
        string $rule,
        array $params,
        SessionState $state,
        ?int $timestamp,
    ): ?\ExecKernel\Exception\RuleCircuitOpenException {
        return $this->ruleCircuitBreaker->violation(
            $this->resolveRuleCircuitKey($rule, $params),
            $this->resolveCircuitTimeMs($state, $timestamp),
            ['rule' => $rule, 'handler' => $this->resolveStringParam($params, 'handler')],
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function assertRuleCircuitAllows(
        string $rule,
        array $params,
        SessionState $state,
        ?int $timestamp,
    ): void {
        if (!$this->shouldApplyRuleCircuit($rule)) {
            return;
        }

        $key = $this->resolveRuleCircuitKey($rule, $params);
        $this->ruleCircuitBreaker->assertAllows($key, $this->resolveCircuitTimeMs($state, $timestamp), [
            'rule' => $rule,
            'handler' => $this->resolveStringParam($params, 'handler'),
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function recordRuleCircuitSuccess(string $rule, array $params): void
    {
        if (!$this->shouldApplyRuleCircuit($rule)) {
            return;
        }

        $this->ruleCircuitBreaker->recordSuccess($this->resolveRuleCircuitKey($rule, $params));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function recordRuleCircuitFailure(
        string $rule,
        array $params,
        SessionState $state,
        ?int $timestamp,
    ): void {
        if (!$this->shouldApplyRuleCircuit($rule)) {
            return;
        }

        $this->ruleCircuitBreaker->recordFailure(
            $this->resolveRuleCircuitKey($rule, $params),
            $this->resolveCircuitTimeMs($state, $timestamp),
        );
    }

    private function shouldApplyRuleCircuit(string $rule): bool
    {
        return $rule === 'custom_rule';
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveRuleCircuitKey(string $rule, array $params): string
    {
        if ($rule !== 'custom_rule') {
            return $rule;
        }

        $handler = $this->resolveStringParam($params, 'handler') ?? 'unknown';

        return $rule . ':' . $handler;
    }

    private function resolveCircuitTimeMs(SessionState $state, ?int $timestamp): int
    {
        $base = $timestamp ?? $state->updatedAt;

        return $base * 1000;
    }
}
