<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\RuleBlockMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RuleBlockMonitorTest extends TestCase
{
    public function testRuleBlockMonitorDetectsHighBlockRatio(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new RuleBlockMonitor(0.3, 3, $sink);

        $monitor->onEvent('navigation.condition.pass', ['graph_code'=>'test-graph','graph_version'=>'','rule' => 'age', 'edge' => 7, 'flow_id' => 4]);
        $monitor->onEvent('navigation.condition.fail', ['graph_code'=>'test-graph','graph_version'=>'','rule' => 'age', 'edge' => 7, 'flow_id' => 4]);
        $monitor->onEvent('navigation.condition.fail', ['graph_code'=>'test-graph','graph_version'=>'','rule' => 'age', 'edge' => 7, 'flow_id' => 4]);

        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.ruleblock.detected', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_rule_block_ratio', $metricNames);
    }
}
