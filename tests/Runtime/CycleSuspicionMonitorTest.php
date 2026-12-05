<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\CycleSuspicionMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class CycleSuspicionMonitorTest extends TestCase
{
    public function testCycleSuspicionDetectsRepeatedPath(): void
    {
        // Thresholds for repeated patterns are injected via the constructor.
        $sink = new InMemoryMonitorTelemetrySink();
        $monitor = new CycleSuspicionMonitor(1, 8, $sink);

        $monitor->onEvent('navigation.session.updated', ['graph_code'=>'test-graph','graph_version'=>'',
            'session_id' => 'sess-001',
            'session' => [
                'history' => [
                    'nodes' => [1, 2, 1, 2],
                ],
            ],
        ]);

        self::assertCount(1, $sink->events());
        self::assertSame('EK:monitor.cycle.suspected', $sink->events()[0]['name']);
        $metricNames = array_column($sink->metrics(), 'name');
        self::assertContains('ek_monitor_cycle_pattern', $metricNames);
    }
}
