<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\NullStopwatch;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\NavigationTimeExceededException;
use ExecKernel\Exception\NodeExecutionTimeExceededException;
use ExecKernel\Exception\PayloadTooLargeException;
use ExecKernel\Exception\RuleEvaluationTimeoutException;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\SessionPersistenceTimeoutException;
use ExecKernel\Exception\UserRuleTooSlowException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PerformanceBudgetTest extends TestCase
{
    public function testNavigatorThrowsWhenNodeExecutionTimeExceeded(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            new FixedStopwatch(21.0),
            performanceBudget: new PerformanceBudget(operationMaxMs: 20.0),
        );

        $graph = $this->buildGraph();
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);

        $this->expectException(NodeExecutionTimeExceededException::class);
        $navigator->navigate($graph, $state, 10, null, 'sess-perf-1', null);
    }

    public function testConditionEvaluatorThrowsWhenCustomRuleTooSlow(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator(
            ['slow_handler' => 'return true;'],
            $dispatcher,
            $timeProvider,
            null,
            new FixedStopwatch(2.0 + 0.5),
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            new PHPDisabledFunctionsDriver(),
            new PerformanceBudget(customRuleMaxMs: 2.0),
        );

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'custom_rule',
                'params' => ['handler' => 'slow_handler'],
            ],
        ]);

        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $edge = $graph->edgesById[10];

        $this->expectException(UserRuleTooSlowException::class);
        $evaluator->evaluateEdge($graph, $edge, $state, 'sess-perf-2', null);
    }

    public function testExpiredSessionRejectsBeforeRulePerformanceBudget(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator(
            ['slow_handler' => 'return true;'],
            $dispatcher,
            $timeProvider,
            stopwatch: new FixedStopwatch(3.0),
            sessionTtlSeconds: 5,
            sandboxDriver: new PHPDisabledFunctionsDriver(),
            performanceBudget: new PerformanceBudget(customRuleMaxMs: 2.0),
        );

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'custom_rule',
                'params' => ['handler' => 'slow_handler'],
            ],
        ]);

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $edge = $graph->edgesById[10];

        $this->expectException(\ExecKernel\Exception\SessionExpiredException::class);
        $evaluator->evaluateEdge($graph, $edge, $state, 'sess-perf-expired', 1700000010);
    }

    public function testConditionEvaluatorThrowsWhenRuleEvaluationExceedsBudget(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $stopwatch = new FixedStopwatch(50.0 + 5.0);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, $stopwatch, performanceBudget: new PerformanceBudget(ruleMaxMs: 50.0));

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 25]), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $edge = $graph->edgesById[10];

        $this->expectException(RuleEvaluationTimeoutException::class);

        try {
            $evaluator->evaluateEdge($graph, $edge, $state, 'sess-perf-3', null);
        } finally {
            self::assertSame(1, $state->currentNodeId);
            self::assertSame([1], $state->history->nodes());
            self::assertSame([], $state->history->edges());
        }
    }

    public function testNavigatorThrowsWhenNavigationExceedsResilienceBudget(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $stopwatch = new FixedStopwatch(5.0 + 0.1);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            $stopwatch,
            performanceBudget: new PerformanceBudget(navigationMaxMs: 5.0),
        );

        $graph = $this->buildGraph();
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);

        $this->expectException(NavigationTimeExceededException::class);

        try {
            $navigator->navigate($graph, $state, 10, null, 'sess-perf-4', null);
        } finally {
            self::assertSame(1, $state->currentNodeId);
            self::assertSame([1], $state->history->nodes());
            self::assertSame([], $state->history->edges());
        }
    }

    public function testGraphRejectsEdgesWithTooManyConditions(): void
    {
        $conditions = [];
        for ($i = 0; $i < PerformanceBudget::MAX_CONDITIONS_PER_EDGE + 1; $i++) {
            $conditions[] = [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ];
        }

        $this->expectException(GraphValidationException::class);
        $this->buildGraph($conditions);
    }

    public function testPayloadBuilderThrowsWhenPayloadTooLarge(): void
    {
        $largeDescription = str_repeat('A', PerformanceBudget::NODE_PAYLOAD_MAX_BYTES + 1024);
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
            'conditions' => [],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio', 'description' => $largeDescription],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'default_lang' => 'es',
        ];

        $graph = (new ArrayGraphLoader($payload))->load(1);
        $builder = new PayloadBuilder();
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);

        $this->expectException(PayloadTooLargeException::class);
        $builder->build($graph, $state, 'es');
    }

    public function testPersistenceTimeoutsSurfaceEkCodeAndPreserveState(): void
    {
        $originalState = new SessionState('1', 1, new Context(['step' => 1]), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $state = new SessionState('1', 2, new Context(['step' => 2]), new History([], [1, 10, 2]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $innerStore = new InMemorySessionStore($originalState, 'sess-persist-1');
        $store = new TimeoutAwareSessionStore(
            $innerStore,
            new FixedStopwatch(20.0 + 1.0),
        );

        try {
            $store->save('sess-persist-1', $state);
            $this->fail('Expected SessionPersistenceTimeoutException not thrown');
        } catch (SessionPersistenceTimeoutException $exception) {
            self::assertSame('EK-PERSIST-003', $exception->ekCode);
            self::assertSame(1, $originalState->currentNodeId);
            self::assertSame(['step' => 1], $originalState->context->all());
            self::assertSame($originalState, $innerStore->load('sess-persist-1'));
            self::assertSame(0, $innerStore->saveCalls);
        }
    }

    public function testPersistenceTimeoutsFallbackToStatelessWhenConfigured(): void
    {
        $originalState = new SessionState('1', 1, new Context(['step' => 1]), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $state = new SessionState('1', 2, new Context(['step' => 2]), new History([], [1, 10, 2]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $innerStore = new InMemorySessionStore($originalState, 'sess-persist-2');
        $store = new TimeoutAwareSessionStore(
            $innerStore,
            new FixedStopwatch(20.0 + 1.0),
            new HashingStateVersioning('signed-hash'),
            true,
        );

        $result = $store->save('sess-persist-2', $state);

        self::assertInstanceOf(SessionPersistenceResult::class, $result);
        self::assertFalse($result->persisted);
        self::assertSame($state, $result->state);
        self::assertSame('signed-hash', $result->stateHash);
        self::assertSame($originalState, $innerStore->load('sess-persist-2'));
        self::assertSame(0, $innerStore->saveCalls);
    }

    public function testPersistenceBudgetCanBeConfiguredOrDisabled(): void
    {
        $state = new SessionState('1', 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $inner = new InMemorySessionStore($state, 'configured');
        foreach ([null, 100.0] as $limit) {
            $store = new TimeoutAwareSessionStore($inner, new FixedStopwatch(100.0), maxDurationMs: $limit);
            self::assertSame($state, $store->load('configured'));
        }
        $store = new TimeoutAwareSessionStore($inner, new FixedStopwatch(100.0), maxDurationMs: 99.0);
        try {
            $store->load('configured');
            self::fail('Expected configured persistence budget rejection');
        } catch (SessionPersistenceTimeoutException $error) {
            self::assertSame('EK-PERSIST-003', $error->ekCode);
            self::assertSame(99.0, $error->context['max_ms']);
        }
    }

    public function testInvalidPersistenceBudgetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TimeoutAwareSessionStore(new InMemorySessionStore(), maxDurationMs: INF);
    }

    public function testPersistenceHardFailureUsesDependencyEkCode(): void
    {
        $state = new SessionState('1', 2, new Context(['step' => 2]), new History([], [1, 10, 2]), 1700000000, 1700000000, 1700000000, flowId: 1);
        $failingStore = new class implements SessionStoreInterface {
            public int $saveCalls = 0;

            public function save(string $sessionId, SessionState $state): SessionPersistenceResult
            {
                $this->saveCalls++;
                throw new \RuntimeException('storage down');
            }

            public function load(string $sessionId): ?SessionState
            {
                return null;
            }

            public function delete(string $sessionId): void
            {
            }
        };

        $store = new TimeoutAwareSessionStore($failingStore, new NullStopwatch());

        $this->expectException(DependencyFailureException::class);
        $this->expectExceptionMessage('Fallo en dependencia externa.');

        try {
            $store->save('sess-hard-failure', $state);
        } finally {
            self::assertSame(1, $failingStore->saveCalls);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $conditions = []): \ExecKernel\Domain\Graph\Graph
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
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'default_lang' => 'es',
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }
}

final class FixedStopwatch implements StopwatchInterface, StopwatchRunningInterface
{
    public function __construct(private readonly float $elapsedMs)
    {
    }

    public function start(): StopwatchRunningInterface
    {
        return $this;
    }

    public function elapsedMs(): float
    {
        return $this->elapsedMs;
    }
}

final class HashingStateVersioning implements StateVersioningInterface
{
    public function __construct(private readonly string $hash)
    {
    }

    public function assertVersion(string $sessionId, SessionState $state, ?string $expectedHash = null): void
    {
    }

    public function hash(SessionState $state): ?string
    {
        return $this->hash;
    }
}

final class InMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions = [];

    public int $saveCalls = 0;

    public function __construct(?SessionState $initialState = null, ?string $sessionId = null)
    {
        if ($initialState instanceof SessionState && $sessionId !== null) {
            $this->sessions[$sessionId] = $initialState;
        }
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        ++$this->saveCalls;
        $this->sessions[$sessionId] = $state;

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }
}
