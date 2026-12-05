<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionCostMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConditionCostMonitorTest extends TestCase
{
    public function testConditionCostAlertCapturesSlowRule(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        // Thresholds are configured by constructor injection in runtime wiring.
        $monitor = new ConditionCostMonitor(75.0, [0.9], 10, $sink);

        $monitor->onEvent('navigation.condition.pass', ['graph_code'=>'test-graph','graph_version'=>'',
            'rule' => 'context_value',
            'duration_ms' => 120,
            'edge_id' => 5,
        ]);

        $stats = $monitor->ruleStats();

        self::assertSame(1, $stats[0]['count']);
        self::assertSame(120.0, $stats[0]['total_duration_ms']);
        self::assertCount(1, $sink->events());
        self::assertSame('EK:monitor.condition.slow', $sink->events()[0]['name']);
        self::assertGreaterThanOrEqual(1, $sink->metrics());
        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_condition_duration_ms', $metricNames);
        self::assertContains('ek_monitor_condition_percentile_ms', $metricNames);
    }
}
