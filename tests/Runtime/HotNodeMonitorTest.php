<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\HotNodeMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class HotNodeMonitorTest extends TestCase
{
    public function testHotNodeAlertTriggersOnThreshold(): void
    {
        // Thresholds are injected via the constructor to match runtime configuration.
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new HotNodeMonitor(2, 300, 10, $sink);

        $monitor->onEvent('runtime.session_started', ['graph_code'=>'test-graph','graph_version'=>'','node' => 5, 'timestamp' => 10]);
        $monitor->onEvent('runtime.session_started', ['graph_code'=>'test-graph','graph_version'=>'','node' => 5, 'timestamp' => 20]);

        self::assertSame([['graph_code'=>'test-graph','graph_version'=>'','node_id'=>5,'visits'=>2]], $monitor->visitCounts());
        self::assertCount(1, $sink->events());
        self::assertSame('EK:monitor.hotnode.detected', $sink->events()[0]['name']);
        $metricNames = array_column($sink->metrics(), 'name');
        self::assertNotContains('ek_graph_node_visits_total', $metricNames);
        self::assertContains('ek_monitor_node_heat_score', $metricNames);
    }
}
