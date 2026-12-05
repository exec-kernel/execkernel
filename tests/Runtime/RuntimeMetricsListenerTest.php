<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphLoadEventContext;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\Observability\RuntimeMetricsCollectorInterface;
use ExecKernel\Observability\RuntimeMetricsListener;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RuntimeMetricsListenerTest extends TestCase
{
    public function testRecordsNodeTimeSpentHistogram(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('runtime.node_time_spent', [
            'node' => 5,
            'graph_code'=>'graph-42',
            'duration_ms' => 120.5,
        ], 42);

        self::assertSame([120.5], $collector->histogram(RuntimeMetricNames::NODE_TIME_SPENT_MS, [
            'graph_code'=>'graph-42','graph_version'=>'',
            'node_id' => 5,
        ]));
    }

    public function testRecordsTimeRuleBlocks(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('navigation.condition.fail', [
            'node_id' => 1,
            'graph_code'=>'graph-7','operation_kind'=>'choose',
            'edge' => 77,
            'rule' => 'time',
            'reason' => 'time_rule_blocked',
            'context' => ['operator' => 'before'],
        ], 7);

        $expectedLabels = [
            'graph_code'=>'graph-7','graph_version'=>'',
            'edge_id' => 77,
            'rule_type' => 'time',
        ];

        self::assertSame(1, $collector->counter(RuntimeMetricNames::RULE_EVALUATIONS, $expectedLabels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::RULE_BLOCKS, $expectedLabels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::EDGE_BLOCKED, $expectedLabels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::NAVIGATION_BLOCKED, [
            'graph_code'=>'graph-7','graph_version'=>'',
            'edge_id' => 77,
            'node_id' => 1,
        ]));

        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKS, [
            'graph_code'=>'graph-7','graph_version'=>'',
            'rule'=>'time',
            'time_type'=>'absolute',
        ]));

        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_EVALUATIONS, [
            'graph_code'=>'graph-7','graph_version'=>'',
            'edge_id' => 77,
            'rule' => 'time',
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_BLOCKED, [
            'graph_code'=>'graph-7','graph_version'=>'',
            'edge_id' => 77,
            'rule' => 'time',
        ]));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::TIME_RULE_TYPE, [
            'graph_code'=>'graph-7','graph_version'=>'',
            'rule' => 'absolute',
        ]));
    }

    public function testRecordsExpirationObservationWithoutClaimingAbandonment(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('runtime.session_expired', ['graph_code'=>'graph-99','session_id'=>'s','reason'=>'ttl'],99);

        self::assertSame(1, $collector->counter(RuntimeMetricNames::SESSION_EXPIRATION_OBSERVED, [
            'graph_code'=>'graph-99','graph_version'=>'','reason'=>'ttl',
        ]));
        self::assertSame(0.0, $collector->gauge(RuntimeMetricNames::SESSION_ACTIVE, [
            'graph_code'=>'graph-99','graph_version'=>'',
        ]));
    }

    public function testRecordsNavigationSuccess(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('navigation.session.updated', [
            'graph_code'=>'graph-10',
            'edge' => 5,
            'from_node' => 2,
            'to_node' => 3,
        ], 10);

        self::assertSame(1, $collector->counter(RuntimeMetricNames::NAVIGATION_SUCCESS, [
            'graph_code'=>'graph-10','graph_version'=>'',
            'node_id' => 2,
            'edge_id' => 5,
        ]));
    }

    public function testTracksActiveSessionsGauge(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('runtime.session_started', [
            'session_id' => 'sess-1','graph_code'=>'graph-13',
            'lang' => 'es',
        ], 13);

        self::assertSame(1.0, $collector->gauge(RuntimeMetricNames::SESSION_ACTIVE, [
            'graph_code'=>'graph-13','graph_version'=>'',
        ]));

        $dispatcher->dispatch('runtime.session_finished', [
            'session_id' => 'sess-1','graph_code'=>'graph-13',
            'node' => 99,
            'session' => [
                'created_at' => 1700000000,
                'updated_at' => 1700000100,
            ],
        ], 13);

        self::assertSame(0.0, $collector->gauge(RuntimeMetricNames::SESSION_ACTIVE, [
            'graph_code'=>'graph-13','graph_version'=>'',
        ]));
    }

    public function testRecordsLoaderMetrics(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $payload = [
            'graph_id' => 3,
            'graph_code' => 'graph-3',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [],
            'metadata' => [],
            'outputs' => [],
            'conditions' => [],
            'webhooks' => [],
        ];

        (new ArrayGraphLoader($payload, $dispatcher, new GraphLoadEventContext('sess', 1700000000)))->load('graph-3');

        $labels = [
            'graph_code'=>'graph-3','graph_version'=>'',
            'loader' => ArrayGraphLoader::class,
        ];

        self::assertCount(1, $collector->histogram(RuntimeMetricNames::LOADER_LATENCY_SECONDS, $labels));
        self::assertSame(2, $collector->counter(RuntimeMetricNames::LOADER_NODES_TOTAL, $labels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::LOADER_EDGES_TOTAL, $labels));
    }

    public function testRecordsChecksumMismatchMetric(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('graph_checksum_mismatch', [
            'graph_code'=>'graph-12','checksum' => 'abc',
            'expected_checksum' => 'def',
            'loader' => ArrayGraphLoader::class,
        ], 12);

        self::assertSame(1, $collector->counter(RuntimeMetricNames::LOADER_CHECKSUM_MISMATCH_TOTAL, [
            'graph_code'=>'graph-12','graph_version'=>'',
            'loader' => ArrayGraphLoader::class,
        ]));
    }

    public function testRecordsGraphInvalidMetric(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('graph_invalid', [
            'graph_code'=>'graph-44','ek_code' => 'EK-GRAPH-001',
            'reason' => 'El grafo no contiene un nodo raíz.',
            'loader' => ArrayGraphLoader::class,
        ], 44);

        self::assertSame(1, $collector->counter(RuntimeMetricNames::LOADER_GRAPH_INVALID_TOTAL, [
            'graph_code'=>'graph-44','graph_version'=>'',
            'loader' => ArrayGraphLoader::class,
            'ek_code' => 'EK-GRAPH-001',
        ]));
    }

    public function testRecordsSchedulerMetrics(): void
    {
        $collector = new SpyRuntimeMetricsCollector();
        $dispatcher = new FlowEventsDispatcher();
        (new RuntimeMetricsListener($collector))->subscribe($dispatcher);

        $dispatcher->dispatch('runtime.temporal.rule_evaluated', [
            'rule'=>'cron','allowed'=>true,'scheduler_instance_id'=>'sched-1',
            'context'=>['latency_ms'=>15],
        ],5);
        $dispatcher->dispatchSchedulerEvent(
            \ExecKernel\Domain\Engine\SchedulerEvent::timeWindowOpened(
                'window','2025-01-01T00:00:00Z','sched-1','g',null,null,'window-1',null,null
            ),5
        );
        self::assertSame(0,$collector->counter(RuntimeMetricNames::SCHEDULER_TICK,[
            'scheduler_instance_id'=>'sched-1','graph_code'=>'','graph_version'=>'',
        ]));

        foreach ([
            new \ExecKernel\Domain\Engine\SchedulerEvent(
                'SCHED.CRON.TRIGGER_FIRED','tick','2025-01-01T00:00:00Z','sched-1','info',
                ['trigger_id'=>'job-1','scheduled_for'=>'2025-01-01T00:00:00Z','latency_ms'=>15],
            ),
            new \ExecKernel\Domain\Engine\SchedulerEvent(
                'SCHED.TASK.ENQUEUED','enqueue','2025-01-01T00:00:00Z','sched-1','info',
                ['task_id'=>'task-1','duration_ms'=>25],
            ),
            new \ExecKernel\Domain\Engine\SchedulerEvent(
                'SCHED.ERROR.TASK_FAILED','failure','2025-01-01T00:00:00Z','sched-1','error',
                ['task_id'=>'task-2','duration_ms'=>30],
            ),
            new \ExecKernel\Domain\Engine\SchedulerEvent(
                'SCHED.TASK.COMPLETED','complete','2025-01-01T00:00:00Z','sched-1','info',
                ['task_id'=>'task-3','duration_ms'=>40],
            ),
        ] as $event) {
            $dispatcher->dispatchSchedulerEvent($event,5);
        }

        $labels = [
            'scheduler_instance_id' => 'sched-1',
            'graph_code'=>'','graph_version'=>'',
        ];

        self::assertSame(1, $collector->counter(RuntimeMetricNames::SCHEDULER_TICK, $labels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::SCHEDULER_TASK, $labels));
        self::assertSame(1, $collector->counter(RuntimeMetricNames::SCHEDULER_TASK_FAILED, $labels));
        self::assertCount(4, $collector->histogram(RuntimeMetricNames::SCHEDULER_LATENCY_SECONDS, $labels));
    }
}

final class SpyRuntimeMetricsCollector implements RuntimeMetricsCollectorInterface
{
    /** @var array<string, int> */
    private array $counters = [];

    /** @var array<string, list<float>> */
    private array $histograms = [];

    /** @var array<string, float> */
    private array $gauges = [];

    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        $key = $this->key($metricName, $labels);
        $this->counters[$key] = ($this->counters[$key] ?? 0) + $amount;
    }

    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
        $key = $this->key($metricName, $labels);
        $this->histograms[$key] = $this->histograms[$key] ?? [];
        $this->histograms[$key][] = $value;
    }

    public function setGauge(string $metricName, float $value, array $labels = []): void
    {
        $key = $this->key($metricName, $labels);
        $this->gauges[$key] = $value;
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
     * @return list<float>
     */
    public function histogram(string $metricName, array $labels): array
    {
        return $this->histograms[$this->key($metricName, $labels)] ?? [];
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function gauge(string $metricName, array $labels): float
    {
        return $this->gauges[$this->key($metricName, $labels)] ?? 0.0;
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
