<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\RuntimeMonitorFactory;
use PHPUnit\Framework\TestCase;

final class RuntimeMonitorFactoryTest extends TestCase
{
    public function testRegistersEnabledMonitors(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $sink = new InMemoryMonitorTelemetrySink();
        $factory = new RuntimeMonitorFactory($dispatcher, [
            'monitors' => [
                'latency' => ['enabled' => true, 'threshold_ms' => 120],
                'hot_nodes' => ['enabled' => false],
            ],
        ]);

        $factory->registerMonitors($sink);

        $dispatcher->dispatch('navigation.end', ['graph_code'=>'g','latency_ms' => 150]);
        $dispatcher->dispatch('runtime.node_visited', ['node_id' => 5, 'timestamp' => 10]);

        $metricNames = array_map(static fn (array $metric): string => $metric['name'], $sink->metrics());

        self::assertContains('ek_monitor_latency_ms', $metricNames);
        self::assertNotContains('ek_graph_node_visits_total', $metricNames);
    }

    public function testLightweightModeSkipsPercentiles(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $sink = new InMemoryMonitorTelemetrySink();
        $factory = new RuntimeMonitorFactory($dispatcher, [
            'monitors' => [
                'mode' => 'lightweight',
                'latency' => ['enabled' => true],
                'condition_cost' => ['enabled' => true],
            ],
        ]);

        $factory->registerMonitors($sink);

        $dispatcher->dispatch('navigation.end', ['graph_code'=>'g','latency_ms' => 100]);
        $dispatcher->dispatch('navigation.condition.pass', ['graph_code'=>'g','rule' => 'costly', 'duration_ms' => 60]);

        $percentileMetrics = array_filter(
            $sink->metrics(),
            static fn (array $metric): bool => str_contains($metric['name'], 'percentile'),
        );

        self::assertSame([], array_values($percentileMetrics));

        $fullDispatcher = new FlowEventsDispatcher();
        $fullSink = new InMemoryMonitorTelemetrySink();
        $fullFactory = new RuntimeMonitorFactory($fullDispatcher, [
            'monitors' => [
                'mode' => 'full',
                'latency' => ['enabled' => true],
                'condition_cost' => ['enabled' => true],
            ],
        ]);

        $fullFactory->registerMonitors($fullSink);

        $fullDispatcher->dispatch('navigation.end', ['graph_code'=>'g','latency_ms' => 100]);
        $fullDispatcher->dispatch('navigation.end', ['graph_code'=>'g','latency_ms' => 110]);
        $fullDispatcher->dispatch('navigation.condition.pass', ['graph_code'=>'g','rule' => 'costly', 'duration_ms' => 60]);
        $fullDispatcher->dispatch('navigation.condition.pass', ['graph_code'=>'g','rule' => 'costly', 'duration_ms' => 70]);

        $fullPercentileMetrics = array_filter(
            $fullSink->metrics(),
            static fn (array $metric): bool => str_contains($metric['name'], 'percentile'),
        );

        self::assertNotEmpty($fullPercentileMetrics);
    }

    public function testRegistersAgentMonitorsWithSpecKeys(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $sink = new InMemoryMonitorTelemetrySink();
        $factory = new RuntimeMonitorFactory($dispatcher, [
            'monitors' => [
                'NodeDropAgent' => ['enabled' => true, 'min_visits' => 1, 'sensitivity' => 1.0],
            ],
        ]);

        $factory->registerMonitors($sink);

        $dispatcher->dispatch('runtime.session_started', [
            'graph_code'=>'g','payload_type'=>'node','node_id' => 7,
            'session_id' => 'sess-1',
        ], 9);
        $dispatcher->dispatch('runtime.session_expired', [
            'graph_code'=>'g','node_id'=>7,'session_id' => 'sess-1',
        ], 9);

        $metricNames = array_map(static fn (array $metric): string => $metric['name'], $sink->metrics());

        self::assertContains('ek_monitor_node_expiry_ratio', $metricNames);
    }
}
