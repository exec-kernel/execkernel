<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\ThroughputMonitor;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ThroughputMonitorTest extends TestCase
{
    public function testThroughputThresholdTriggersAlert(): void
    {
        // Thresholds and window size are injected via constructor configuration.
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new ThroughputMonitor(60, 2, ['choose'], $sink);

        $monitor->onEvent('runtime.operation.outcome', ['graph_code'=>'g','operation_kind'=>'choose','success'=>true,'timestamp' => 100]);
        $monitor->onEvent('runtime.operation.outcome', ['graph_code'=>'g','operation_kind'=>'choose','success'=>true,'timestamp' => 120]);

        $window = $monitor->currentWindow()[0];
        self::assertSame(2, $window['count']);
        self::assertCount(1, $sink->events());
        self::assertSame('EK:monitor.throughput.high', $sink->events()[0]['name']);
        self::assertSame('ek_monitor_throughput_per_sec', $sink->metrics()[0]['name']);
    }
}
