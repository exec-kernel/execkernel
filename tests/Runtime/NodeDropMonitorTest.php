<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\NodeDropMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class NodeDropMonitorTest extends TestCase
{
    public function testNodeDropMonitorEmitsAlertWhenDropRateSpikes(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new NodeDropMonitor(2, 1.5, $sink);

        $scope=['graph_code'=>'g'];
        foreach (['a','b'] as $session) {
            $monitor->onEvent('runtime.session_started',$scope+['node'=>1,'session_id'=>$session,'payload_type'=>'node']);
            $monitor->onEvent('navigation.session.updated',$scope+['session_id'=>$session,'from_node'=>1,'to_node'=>0,'terminal'=>true]);
        }
        foreach (['c','d'] as $session) {
            $monitor->onEvent('runtime.session_started',$scope+['node'=>2,'session_id'=>$session,'payload_type'=>'node']);
            $monitor->onEvent('runtime.session_expired',$scope+['node_id'=>2,'session_id'=>$session]);
        }
        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.node.expiry.high', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_node_expiry_ratio', $metricNames);
    }
}
