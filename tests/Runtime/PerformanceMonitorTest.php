<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\PerformanceMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PerformanceMonitorTest extends TestCase
{
    public function testPerformanceMonitorEmitsDegradationAlert(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new PerformanceMonitor(1.3, 3, 0.95, $sink);

        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 100, 'edge' => 1, 'flow_id' => 1]);
        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 110, 'edge' => 1, 'flow_id' => 1]);
        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 120, 'edge' => 1, 'flow_id' => 1]);

        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 200, 'edge' => 1, 'flow_id' => 1]);
        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 210, 'edge' => 1, 'flow_id' => 1]);
        $monitor->onEvent('navigation.end', ['graph_code'=>'test-graph','graph_version'=>'','latency_ms' => 220, 'edge' => 1, 'flow_id' => 1]);

        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.performance.degraded', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_performance_percentile_ms', $metricNames);
    }
}
