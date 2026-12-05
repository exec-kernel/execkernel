<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\RulePressureMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RulePressureMonitorTest extends TestCase
{
    public function testRulePressureMonitorDetectsExcessiveRules(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new RulePressureMonitor(1.5, 1, $sink);

        $monitor->onEvent('navigation.conditions.start', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 9, 'flow_id' => 3,'conditions_total'=>2]);
        $monitor->onEvent('navigation.condition.pass', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 9, 'rule' => 'alpha', 'flow_id' => 3]);
        $monitor->onEvent('navigation.condition.pass', ['graph_code'=>'test-graph','graph_version'=>'','edge' => 9, 'rule' => 'beta', 'flow_id' => 3]);

        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.rulepressure.detected', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_declared_conditions_per_edge', $metricNames);
    }
}
