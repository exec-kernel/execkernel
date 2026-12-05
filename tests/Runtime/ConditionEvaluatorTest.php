<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreaker;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreakerConfig;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\RuleCircuitOpenException;
use ExecKernel\Exception\SandboxRuntimeException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Exception\TemporalValidationException;
use ExecKernel\Exception\UnknownRuleTypeException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\RuntimeMetricsCollectorInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConditionEvaluatorTest extends TestCase
{
    private const DEFAULT_TIMESTAMP = 1700000000;

    private function buildEvaluator(
        array $customRules = [],
        ?FlowEventsDispatcher $dispatcher = null,
        ?\ExecKernel\Domain\Engine\DateTimeEvaluator $dateTimeEvaluator = null,
        ?\ExecKernel\Domain\Engine\StopwatchInterface $stopwatch = null,
        ?int $sessionTtlSeconds = null,
        ?SessionExpirationPolicy $sessionExpirationPolicy = null,
        ?\ExecKernel\Observability\LoggerAdapterInterface $logger = null,
        ?\ExecKernel\Observability\TraceAdapterInterface $traceEmitter = null,
        ?\ExecKernel\Observability\ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?\ExecKernel\Observability\MetricsAdapterInterface $metricsCollector = null,
        ?RuleCircuitBreaker $ruleCircuitBreaker = null,
        ?SandboxDriverInterface $sandboxDriver = null,
    ): ConditionEvaluator {
        $dispatcher = $dispatcher ?? new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(self::DEFAULT_TIMESTAMP);

        return new ConditionEvaluator(
            $customRules,
            $dispatcher,
            $timeProvider,
            $dateTimeEvaluator,
            $stopwatch,
            $sessionTtlSeconds,
            $sessionExpirationPolicy,
            $logger,
            $traceEmitter,
            $errorTelemetryEmitter,
            $metricsCollector,
            $ruleCircuitBreaker,
            $sandboxDriver,
        );
    }

    public function testVisitedNodeRuleAllowsWhenVisited(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'visited_node',
                'params' => ['node_id' => 1],
            ],
        ]);

        $state = $this->buildState(new Context(), new History([], [1]));
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertTrue($result->allowed);
    }

    public function testVisitedNodeRuleBlocksWhenNotVisited(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'visited_node',
                'params' => ['node_id' => 5, 'must_be_visited' => true],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertFalse($result->allowed);
        self::assertSame('visited_node', $result->rule);
    }

    public function testSelectedEdgeRuleHonorsHistory(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'selected_edge',
                'params' => ['edge_id' => 99, 'must_be_used' => false],
            ],
        ]);

        $history = new History([99], [1]);
        $state = $this->buildState(new Context(), $history);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertFalse($result->allowed);
        self::assertSame('selected_edge', $result->rule);
    }

    public function testContextValueRuleEvaluatesOperators(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $state = $this->buildState(new Context(['age' => 20]));
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertTrue($result->allowed);
    }

    public function testCustomRuleUsesRegisteredHandler(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'custom_rule',
                'params' => ['handler' => 'is_even', 'args' => ['value' => 2]],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([
            'is_even' => 'return (($args["value"] ?? 0) % 2) === 0;',
        ], new FlowEventsDispatcher(), stopwatch: new \ExecKernel\Domain\Engine\NullStopwatch(), sandboxDriver: new PHPDisabledFunctionsDriver());

        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertTrue($result->allowed);
    }

    public function testCustomRuleCircuitBreakerOpensAndRecovers(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'custom_rule',
                'params' => ['handler' => 'flaky'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];
        $sandboxDriver = new class() implements SandboxDriverInterface {
            private int $attempts = 0;

            public function execute(string $code, array $context): SandboxResult
            {
                $this->attempts++;
                if ($this->attempts <= 2) {
                    return new SandboxResult(false, 'SANDBOX_RUNTIME_ERROR');
                }

                return new SandboxResult(true, null);
            }

            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        $evaluator = $this->buildEvaluator(
            [
                'flaky' => 'return true;',
            ],
            new FlowEventsDispatcher(),
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            new RuleCircuitBreaker(new RuleCircuitBreakerConfig(2, 2000)),
            $sandboxDriver,
        );

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_000);
            self::fail('Se esperaba el fallo de la regla.');
        } catch (SandboxRuntimeException) {
        }

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_001);
            self::fail('Se esperaba el fallo de la regla.');
        } catch (SandboxRuntimeException) {
        }

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_001);
            self::fail('Se esperaba el circuito abierto.');
        } catch (RuleCircuitOpenException $exception) {
            self::assertSame('EK-RULE-006', $exception->ekCode);
        }

        self::assertSame(2, $sandboxDriver->attempts());

        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_003);
        self::assertTrue($result->allowed);
        self::assertSame(3, $sandboxDriver->attempts());

        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_004);
        self::assertTrue($result->allowed);
        self::assertSame(4, $sandboxDriver->attempts());
    }

    public function testUnknownRuleThrows(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'unknown_rule',
                'params' => [],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(UnknownRuleTypeException::class);

        $evaluator->evaluateEdge($graph, $edge, $state);
    }

    public function testInvalidOperatorThrows(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '???', 'value' => 18],
            ],
        ]);

        $state = $this->buildState(new Context(['age' => 10]));
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state);
    }

    public function testTimeWindowRuleUsesTimeProviderWhenTimestampMissing(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['start_date' => '2025-01-01'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertFalse($result->allowed);
        self::assertSame('time_window', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testTimeWindowRuleRejectsInvalidDate(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['start_date' => '2025-99-99'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_000);
    }

    public function testTimeWindowRuleRejectsInvalidTime(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['start_time' => '9:00'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_000);
    }

    public function testTimeWindowRuleRejectsInvalidWeekdays(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['weekdays' => ['monday', 'funday']],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_000);
    }

    public function testTimeWindowRuleEmitsFeTimeCodeAndTelemetry(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['start_date' => '2099-01-01'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $evaluator = $this->buildEvaluator([], $dispatcher);
        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-010', 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('EK-TIME-001', $result->ekCode);

        $events = $dispatcher->stopCapture();
        $failed = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === 'navigation.condition.fail',
        ));

        self::assertCount(1, $failed);
        self::assertSame('EK-TIME-001', $failed[0]['payload']['ek_code']);
        self::assertSame('time_window', $failed[0]['payload']['rule']);
    }

    public function testSessionAgeRuleBlocksWhenOutsideRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'session_age',
                'params' => ['min' => 20],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), self::DEFAULT_TIMESTAMP);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000005);

        self::assertFalse($result->allowed);
        self::assertSame('session_age', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testSessionExpirationIsDetectedAndEmitsEvent(): void
    {
        $graph = $this->buildGraph();
        $state = $this->buildState(new Context(), new History([], [1]), 1_700_000_000);
        $edge = $graph->edgesById[10];

        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $evaluator = $this->buildEvaluator([], $dispatcher, null, null, 10);

        $this->expectException(SessionExpiredException::class);

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, 'sess-exp', 1_700_000_020);
        } finally {
            $events = $dispatcher->stopCapture();
            $expired = array_values(array_filter(
                $events,
                static fn (array $event): bool => $event['event'] === 'runtime.session_expired',
            ));
            self::assertCount(1, $expired);
            $payload=$expired[0]['payload'];
            self::assertSame('EK-TIME-002',$payload['ek_code']);
            self::assertSame(20,$payload['session_age']);
            self::assertSame('sess-exp',$payload['session_id']);
            self::assertSame('1',$payload['graph_code']);
            self::assertSame('ttl',$payload['reason']);
            self::assertSame(1700000020,$payload['observed_at']);
            self::assertNotEmpty($payload['runtime_event_id']);
            self::assertSame('diagnostic',$payload['event_phase']);
            self::assertSame([],array_values(array_filter($events,fn($e)=>str_starts_with($e['event'],'SCHED.'))));
        }
    }

    public function testEpochZeroSessionWithoutExpirationPolicyIsActive(): void
    {
        $graph = $this->buildGraph();
        $state = $this->buildState(new Context(), new History([], [1]), 0, 0, 0);
        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        self::assertTrue($evaluator->evaluateEdge($graph, $graph->edgesById[10], $state, 'sess-epoch', 1_700_000_000)->allowed);
    }

    public function testIdleExpirationCountsEpochZeroAsActivity(): void
    {
        $graph = $this->buildGraph();
        $state = $this->buildState(new Context(), new History([], [1]), 0, 0, 0);
        $policy = new SessionExpirationPolicy(null, 5, null);
        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher(), null, null, null, $policy);
        self::assertTrue($evaluator->evaluateEdge($graph, $graph->edgesById[10], $state, 'sess-idle-epoch', 4)->allowed);
        $this->expectException(SessionExpiredException::class);
        $evaluator->evaluateEdge($graph, $graph->edgesById[10], $state, 'sess-idle-epoch', 5);
    }

    public function testTimeWindowRuleEmitsTemporalObservation(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => [
                    'start_date' => '2023-11-01',
                    'end_date' => '2023-11-30',
                    'window_id' => 'win-2023-11',
                ],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $evaluator = $this->buildEvaluator([], $dispatcher);
        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-window', 1_700_000_000);

        self::assertTrue($result->allowed);

        $events = $dispatcher->stopCapture();
        $windowOpened = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === 'runtime.temporal.rule_evaluated',
        ));

        self::assertCount(1, $windowOpened);
        $payload = $windowOpened[0]['payload'];
        self::assertSame('diagnostic',$payload['event_phase']);
        self::assertTrue($payload['allowed']);
        self::assertSame('time_window',$payload['rule']);
        self::assertSame(0,$payload['rule_index']);
        self::assertNotEmpty($payload['runtime_event_id']);
        self::assertArrayHasKey('occurred_at',$payload);
        self::assertSame('1',$payload['graph_code']);
        self::assertSame(1,$payload['node_id']);
        self::assertSame(10,$payload['edge_id']);
        self::assertSame('win-2023-11',$payload['window_id']);
        self::assertSame('2023-11-01',$payload['params']['start_date']);
        self::assertSame('2023-11-30',$payload['params']['end_date']);
        self::assertNotContains('cron_trigger_fired',array_column($events,'event'));
    }

    public function testIdleExpirationIsDetected(): void
    {
        $graph = $this->buildGraph();
        $state = $this->buildState(new Context(), new History([], [1]), 1_700_000_000, 1_700_000_000, 1_700_000_000);
        $edge = $graph->edgesById[10];

        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $policy = new SessionExpirationPolicy(null, 5, null);
        $evaluator = $this->buildEvaluator([], $dispatcher, null, null, null, $policy);

        $this->expectException(SessionExpiredException::class);

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, 'sess-idle', 1_700_000_010);
        } finally {
            $events = $dispatcher->stopCapture();
            $expired = array_values(array_filter(
                $events,
                static fn (array $event): bool => $event['event'] === 'runtime.session_expired',
            ));

            self::assertCount(1, $expired);
            self::assertSame('idle_timeout', $expired[0]['payload']['reason']);
        }
    }

    public function testInvalidTimeWindowThrowsValidationException(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => ['start_date' => '2025-02-01', 'end_date' => '2025-01-01'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History([], [1]), 1_700_000_000);
        $edge = $graph->edgesById[10];

        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $evaluator = $this->buildEvaluator([], $dispatcher);

        $this->expectException(TemporalValidationException::class);

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, 'sess-tw', 1_700_000_010);
        } finally {
            $events = $dispatcher->stopCapture();
            $invalid = array_values(array_filter(
                $events,
                static fn (array $event): bool => $event['event'] === 'navigation.conditions.invalid',
            ));

            self::assertCount(1, $invalid);
            self::assertSame('EK-VALIDATION-001', $invalid[0]['payload']['ek_code']);
        }
    }

    public function testDateEqualsAllowsMatchingMoment(): void
    {
        $timestamp = self::DEFAULT_TIMESTAMP; // 2023-11-14T22:13:20+00:00
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_equals',
                'params' => ['value' => '2023-11-14T22:13:20+00:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, $timestamp);

        self::assertTrue($result->allowed);
    }

    public function testDateAfterBlocksWhenNowIsBefore(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_after',
                'params' => ['value' => '2023-11-15T00:00:00+00:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('date_after', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testDateBeforeBlocksWhenNowIsAfter(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_before',
                'params' => ['value' => '2023-11-14T00:00:00+00:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('date_before', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testDateEqualsBlocksWhenNotEqual(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_equals',
                'params' => ['value' => '2023-11-14T22:13:20+00:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000001);

        self::assertFalse($result->allowed);
        self::assertSame('date_equals', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testDateRulesValidateParameters(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_after',
                'params' => ['value' => 'invalid-date'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);
    }

    public function testDateRangeRuleAllowsWithinRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_range',
                'params' => ['start_date' => '2023-11-01', 'end_date' => '2023-11-30'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertTrue($result->allowed);
    }

    public function testDateRangeRuleBlocksOutsideRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_range',
                'params' => ['start_date' => '2023-11-15', 'end_date' => '2023-11-16'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('date_range', $result->rule);
    }

    public function testDateRangeRuleRequiresLimits(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'date_range',
                'params' => [],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);
    }

    public function testTimeRangeRuleAllowsWithinRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_range',
                'params' => ['start_time' => '22:00', 'end_time' => '23:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertTrue($result->allowed);
    }

    public function testTimeRangeRuleBlocksOutsideRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_range',
                'params' => ['start_time' => '08:00', 'end_time' => '10:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('time_range', $result->rule);
    }

    public function testTimeRangeRuleValidatesFormat(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_range',
                'params' => ['start_time' => '9:00'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);
    }

    public function testWeekdayRuleAllowsWhenMatchingDay(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'weekday',
                'params' => ['weekdays' => ['tuesday', 'wednesday']],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertTrue($result->allowed);
    }

    public function testWeekdayRuleBlocksWhenNotAllowed(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'weekday',
                'params' => ['weekdays' => ['monday']],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('weekday', $result->rule);
    }

    public function testWeekdayRuleRequiresList(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'weekday',
                'params' => ['weekdays' => []],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);
    }

    public function testAbsoluteRuleAllowsWithinBounds(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'absolute',
                'params' => [
                    'after' => '2023-11-14T00:00:00+00:00',
                    'before' => '2023-11-15T00:00:00+00:00',
                ],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertTrue($result->allowed);
    }

    public function testAbsoluteRuleBlocksOutsideBounds(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'absolute',
                'params' => [
                    'after' => '2023-11-15T00:00:00+00:00',
                ],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('absolute', $result->rule);
    }

    public function testAbsoluteRuleRequiresConstraints(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'absolute',
                'params' => [],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);
    }

    public function testTimeRuleBeforeAllowsNowSource(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'before',
                    'source' => 'now',
                    'target' => '2025-01-01T00:00:00+00:00',
                ],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), 1700000000);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertTrue($result->allowed);
    }

    public function testTimeRuleAfterBlocksWhenNotReached(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'after',
                    'source' => 'session_start',
                    'target' => '2099-01-01T00:00:00+00:00',
                ],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), 1700000000);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('time', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testTimeRuleBetweenBlocksOutsideRange(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'between',
                    'source' => 'last_transition',
                    'target' => ['2099-01-01', '2099-12-31'],
                ],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), 1700000000);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, 1700000000);

        self::assertFalse($result->allowed);
        self::assertSame('time', $result->rule);
    }

    public function testTimeRuleOlderThanAllowsWhenSessionIsOldEnough(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'older_than',
                    'source' => 'session_start',
                    'target' => 600,
                ],
            ],
        ]);

        $createdAt = 1700000000;
        $now = 1700001000;
        $state = $this->buildState(new Context(), new History(), $createdAt);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, $now);

        self::assertTrue($result->allowed);
    }

    public function testTimeRuleYoungerThanUsesContextSource(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'younger_than',
                    'source' => 'context[last_seen]',
                    'target' => 600,
                ],
            ],
        ]);

        $now = 1700001000;
        $context = new Context(['last_seen' => 1700000700]);
        $state = $this->buildState($context, new History(), 1700000000);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, $now);

        self::assertTrue($result->allowed);
    }

    public function testTimeRuleRejectsInvalidTarget(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time',
                'params' => [
                    'operator' => 'between',
                    'source' => 'now',
                    'target' => '2024-01-01',
                ],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());

        $this->expectException(InvalidRuleFormatException::class);

        $evaluator->evaluateEdge($graph, $edge, $state, null, 1_700_000_000);
    }

    public function testCronRuleAllowsWhenExpressionMatches(): void
    {
        $timestamp = (new DateTimeImmutable('2023-11-14 12:00:00', new DateTimeZone('UTC')))->getTimestamp();

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'cron',
                'params' => ['expression' => '0 12 * * *'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), $timestamp);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, $timestamp);

        self::assertTrue($result->allowed);
    }

    public function testCronRuleBlocksWhenNotDue(): void
    {
        $timestamp = (new DateTimeImmutable('2023-11-14 09:30:00', new DateTimeZone('UTC')))->getTimestamp();

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'cron',
                'params' => ['expression' => '0 8 * * *'],
            ],
        ]);

        $state = $this->buildState(new Context(), new History(), $timestamp);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], new FlowEventsDispatcher());
        $result = $evaluator->evaluateEdge($graph, $edge, $state, null, $timestamp);

        self::assertFalse($result->allowed);
        self::assertSame('cron', $result->rule);
        self::assertSame('EK-TIME-001', $result->ekCode);
    }

    public function testInvalidCronExpressionThrowsValidationException(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'cron',
                'params' => ['expression' => 'invalid expression'],
            ],
        ]);

        $state = $this->buildState();
        $edge = $graph->edgesById[10];
        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $evaluator = $this->buildEvaluator([], $dispatcher);

        $this->expectException(TemporalValidationException::class);

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, 'cron-session', 1_700_000_000);
        } finally {
            $events = $dispatcher->stopCapture();
            $invalid = array_values(array_filter(
                $events,
                static fn (array $event): bool => $event['event'] === 'navigation.conditions.invalid',
            ));

            self::assertCount(1, $invalid);
            self::assertSame('cron', $invalid[0]['payload']['rule']);
            self::assertSame('EK-VALIDATION-001', $invalid[0]['payload']['ek_code']);
        }
    }

    public function testTimeRuleMetricsIncrementOnAllowedEvaluation(): void
    {
        $collector = new CollectingRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => [
                    'start_date' => '2023-01-01',
                    'end_date' => '2023-12-31',
                ],
            ],
        ]);

        $now = (new DateTimeImmutable('2023-06-01 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $state = $this->buildState(new Context(), new History(), $now - 100, $now - 100, $now - 100);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], $dispatcher, null, null, null, null, null, null, null, $collector);
        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-allowed', $now);

        self::assertTrue($result->allowed);
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_EVALUATIONS, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'edge_id' => 10,
        ]));
        self::assertSame(0, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKED, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'edge_id' => 10,
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_TYPE, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'window',
        ]));
        self::assertSame(0, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKS, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'time_type' => 'window',
        ]));
    }

    public function testTimeRuleMetricsIncrementOnBlockedEvaluation(): void
    {
        $collector = new CollectingRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'time_window',
                'params' => [
                    'start_date' => '2023-01-01',
                    'end_date' => '2023-01-15',
                ],
            ],
        ]);

        $now = (new DateTimeImmutable('2023-02-01 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
        $state = $this->buildState(new Context(), new History(), $now - 100, $now - 100, $now - 100);
        $edge = $graph->edgesById[10];

        $evaluator = $this->buildEvaluator([], $dispatcher, null, null, null, null, null, null, null, $collector);
        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-blocked', $now);

        self::assertFalse($result->allowed);
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_EVALUATIONS, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'edge_id' => 10,
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKED, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'edge_id' => 10,
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_TYPE, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'window',
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKS, [
            'graph_code' => '1', 'graph_version' => '',
            'rule' => 'time_window',
            'time_type' => 'window',
        ]));
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $conditions = []): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'conditions' => $conditions,
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    private function buildState(
        ?Context $context = null,
        ?History $history = null,
        ?int $createdAt = null,
        ?int $updatedAt = null,
        ?int $lastTransitionAt = null,
    ): SessionState {
        $context = $context ?? new Context();
        $history = $history ?? new History();
        $createdAt = $createdAt ?? 1700000000;
        $updatedAt = $updatedAt ?? $createdAt;
        $lastTransitionAt = $lastTransitionAt ?? $updatedAt;

        return new SessionState('1', 1, $context, $history, $createdAt, $updatedAt, $lastTransitionAt, flowId: 1);
    }
}

final class CollectingRuntimeMetricsCollector implements RuntimeMetricsCollectorInterface
{
    /** @var array<string, int> */
    private array $counters = [];

    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        $key = $this->key($metricName, $labels);
        $this->counters[$key] = ($this->counters[$key] ?? 0) + $amount;
    }

    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
        // Not required for these tests.
    }

    public function setGauge(string $metricName, float $value, array $labels = []): void
    {
        // Not required for these tests.
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function counter(string $metricName, array $labels): int
    {
        return $this->counters[$this->key($metricName, $labels)] ?? 0;
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    private function key(string $metricName, array $labels): string
    {
        ksort($labels);

        return $metricName . '|' . json_encode($labels, JSON_THROW_ON_ERROR);
    }
}
