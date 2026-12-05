<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\CycleStormMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class CycleStormMonitorTest extends TestCase
{
    public function testCycleStormMonitorDetectsSpike(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new CycleStormMonitor(2, 60, $sink);

        $monitor->onEvent('navigation.cycle.detected', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 5, 'flow_id' => 7, 'timestamp' => 100]);
        $monitor->onEvent('navigation.cycle.detected', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 6, 'flow_id' => 7, 'timestamp' => 110]);
        $monitor->onEvent('navigation.cycle.detected', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 7, 'flow_id' => 7, 'timestamp' => 120]);

        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.cyclestorm.detected', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_cycle_window_count', $metricNames);
    }
}
