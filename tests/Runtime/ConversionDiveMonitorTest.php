<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConversionDiveMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConversionDiveMonitorTest extends TestCase
{
    public function testConversionDiveMonitorEmitsAlertOnDrop(): void
    {
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new ConversionDiveMonitor(3, 0.7, null, 5, $sink);

        $scope=['graph_code'=>'g'];
        foreach (['a','b','c'] as $session) { $monitor->onEvent('runtime.session_started',$scope+['session_id'=>$session]); }
        foreach (['a','b','c'] as $session) { $monitor->onEvent('runtime.session_finished',$scope+['session_id'=>$session]); }
        foreach (['d','e','f'] as $session) { $monitor->onEvent('runtime.session_started',$scope+['session_id'=>$session]); }
        $monitor->onEvent('runtime.session_finished',$scope+['session_id'=>'d']);
        $monitor->onEvent('runtime.session_expired',$scope+['session_id'=>'e']);
        $monitor->onEvent('runtime.session_expired',$scope+['session_id'=>'e']);
        $monitor->onEvent('runtime.session_expired',$scope+['session_id'=>'f']);

        $eventNames = array_column($sink->events(), 'name');
        self::assertContains('EK:monitor.conversion.dive', $eventNames);

        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_observed_completion_ratio', $metricNames);
    }
}
