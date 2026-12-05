<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\LatencyMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class LatencyMonitorTest extends TestCase
{
    public function testLatencyMonitorEmitsEventsAndPercentiles(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new LatencyMonitor(100.0, [0.9], 5, 1.2, $sink);

        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 80, 'node_id' => 1]);
        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 150, 'node_id' => 1]);

        self::assertNotEmpty($sink->metrics());

        $latencyMetrics = array_filter(
            $sink->metrics(),
            static fn (array $metric): bool => $metric['name'] === 'ek_monitor_latency_ms',
        );

        $percentileMetrics = array_filter(
            $sink->metrics(),
            static fn (array $metric): bool => $metric['name'] === 'ek_monitor_latency_percentile_ms',
        );

        self::assertNotEmpty($latencyMetrics);
        self::assertNotEmpty($percentileMetrics);
        self::assertGreaterThanOrEqual(1, count($sink->events()));
        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.latency.high', $eventNames);
    }
}
