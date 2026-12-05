<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ErrorRateMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ErrorRateMonitorTest extends TestCase
{
    public function testErrorRateAlertTriggersAfterThreshold(): void
    {
        // Thresholds are injected by constructor to align with runtime config.
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new ErrorRateMonitor(0.5,2,['choose'],$sink);
        $scope=['graph_code'=>'g','operation_kind'=>'choose'];
        $monitor->onEvent('runtime.operation.outcome',$scope+['success'=>true]);
        $monitor->onEvent('runtime.operation.outcome',$scope+['success'=>false]);
        $monitor->onEvent('runtime.error_detected',$scope+['error'=>['ek_code'=>'EK-RULE-003']]);
        $stats=$monitor->stats()[0];
        self::assertSame(2,$stats['total_count']);
        self::assertSame(1,$stats['error_count']);
        self::assertCount(1, $sink->events());
        self::assertSame('EK:monitor.error.rate.high', $sink->events()[0]['name']);
        self::assertSame('ek_monitor_error_rate', $sink->metrics()[0]['name']);
    }
}
