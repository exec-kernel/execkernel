<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\NullStopwatch;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\NullStateVersioning;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\RuntimeMetricsCollectorInterface;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RuntimeMetricsTest extends TestCase
{
    public function testTransitionMetricsIncrementOnChoose(): void
    {
        $collector = new ArrayRuntimeMetricsCollector();
        $engine = $this->buildEngine($collector);
        $graph = $this->buildGraph();

        $result = $engine->start($graph, 'es', new Context(), false, 'sess-1', 1700000000);
        $engine->choose($graph, $result->state, 10, 'es', null, false, 'sess-1', 1700000001);

        self::assertSame(1, $collector->counter(RuntimeMetricNames::TRANSITION_COUNT, [
            'graph_code' => '1', 'graph_version' => '',
            'node_id' => 1,
            'edge_id' => 10,
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::NAVIGATION_SUCCESS, [
            'graph_code' => '1', 'graph_version' => '',
            'node_id' => 1,
            'edge_id' => 10,
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::EDGE_USAGE, [
            'graph_code' => '1', 'graph_version' => '',
            'edge_id' => 10,
            'from_node' => 1,
            'to_node' => 2,
        ]));
    }

    public function testBlockedEdgeIncrementsRuleAndEdgeMetrics(): void
    {
        $collector = new ArrayRuntimeMetricsCollector();
        $engine = $this->buildEngine($collector);
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $result = $engine->start($graph, 'es', new Context(['age' => 10]), false, 'sess-2', 1700000000);

        try {
            $engine->choose($graph, $result->state, 10, 'es', null, false, 'sess-2', 1700000001);
            self::fail('Expected ForbiddenEdgeException was not thrown.');
        } catch (ForbiddenEdgeException) {
            self::assertSame(1, $collector->counter(RuntimeMetricNames::EDGE_BLOCKED, [
                'graph_code' => '1', 'graph_version' => '',
                'edge_id' => 10,
                'rule_type' => 'context_value',
            ]));
            self::assertSame(1, $collector->counter(RuntimeMetricNames::NAVIGATION_BLOCKED, [
                'graph_code' => '1', 'graph_version' => '',
                'node_id' => 1,
                'edge_id' => 10,
            ]));
            self::assertSame(1, $collector->counter(RuntimeMetricNames::RULE_BLOCKS, [
                'graph_code' => '1', 'graph_version' => '',
                'edge_id' => 10,
                'rule_type' => 'context_value',
            ]));
        }
    }

    public function testSessionPersistenceEmitsLatencyMetrics(): void
    {
        $collector = new ArrayRuntimeMetricsCollector();
        $innerStore = new MetricsSessionStoreStub();
        $store = new TimeoutAwareSessionStore(
            $innerStore,
            new NullStopwatch(),
            new NullStateVersioning(),
            false,
            $collector,
        );

        $state = new SessionState(
            '1',
            1,
            new Context(['step' => 1]),
            new History([], [1]),
            0,
            0,
            0,
            flowId: 1,
        );

        $store->save('sess-metrics-1', $state);
        $store->load('sess-metrics-1');

        self::assertSame(1, $collector->histogram(RuntimeMetricNames::SESSION_WRITE_TIME, []));
        self::assertSame(1, $collector->histogram(RuntimeMetricNames::SESSION_READ_TIME, []));
    }

    private function buildEngine(ArrayRuntimeMetricsCollector $collector): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator(
            [],
            $dispatcher,
            $timeProvider,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $collector,
        );
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher, null, $collector),
            $dispatcher,
            metricsCollector: $collector,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            metricsCollector: $collector,
        );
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

final class ArrayRuntimeMetricsCollector implements RuntimeMetricsCollectorInterface
{
    /** @var array<string, int> */
    private array $counters = [];

    /** @var array<string, int> */
    private array $histograms = [];

    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        $key = $this->key($metricName, $labels);
        $this->counters[$key] = ($this->counters[$key] ?? 0) + $amount;
    }

    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
        $key = $this->key($metricName, $labels);
        $this->histograms[$key] = ($this->histograms[$key] ?? 0) + 1;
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
        $key = $this->key($metricName, $labels);

        return $this->counters[$key] ?? 0;
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function histogram(string $metricName, array $labels): int
    {
        $key = $this->key($metricName, $labels);

        return $this->histograms[$key] ?? 0;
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

final class MetricsSessionStoreStub implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions = [];

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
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
