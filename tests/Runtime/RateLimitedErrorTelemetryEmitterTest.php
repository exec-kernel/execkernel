<?php

declare(strict_types=1);

use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RateLimitedErrorTelemetryEmitterTest extends TestCase
{
    public function testRepeatedErrorsAreSuppressedWithinWindow(): void
    {
        $inner = new RecordingErrorTelemetryEmitter();
        $clock=0;
        $emitter = new RateLimitedErrorTelemetryEmitter($inner, 5, 10, false,function()use(&$clock){return $clock;});

        $event = [
            'error_code' => 'EK-NAV-001',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:00Z',
        ];

        $emitter->emit($event);
        $clock=3;
        $emitter->emit([
            'error_code' => 'EK-NAV-001',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:03Z',
        ]);
        $clock=6;
        $emitter->emit([
            'error_code' => 'EK-NAV-001',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:06Z',
        ]);

        self::assertCount(2, $inner->events());
    }

    public function testDebugModeEmitsAllEvents(): void
    {
        $inner = new RecordingErrorTelemetryEmitter();
        $emitter = new RateLimitedErrorTelemetryEmitter($inner, 5, 10, true, null, 'RULE_FAILURE');

        $event = [
            'error_code' => 'EK-NAV-001',
            'severity' => 'INFO',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:00Z',
        ];

        $emitter->emit($event);
        $emitter->emit($event);

        self::assertCount(2, $inner->events());
    }

    public function testSeverityFilterSkipsLowSeverityEventsInProduction(): void
    {
        $inner = new RecordingErrorTelemetryEmitter();
        $emitter = new RateLimitedErrorTelemetryEmitter($inner, 5, 10, false, null, 'RULE_FAILURE');

        $emitter->emit([
            'error_code' => 'EK-WARN-030',
            'severity' => 'warning',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:00Z',
        ]);

        $emitter->emit([
            'error_code' => 'EK-RULE-020',
            'severity' => 'RULE_FAILURE',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:01Z',
        ]);

        self::assertCount(1, $inner->events());
    }

    public function testSeverityWhitelistOverridesMinimumSeverity(): void
    {
        $inner = new RecordingErrorTelemetryEmitter();
        $emitter = new RateLimitedErrorTelemetryEmitter($inner, 5, 10, false, null, null, ['INFO']);

        $emitter->emit([
            'error_code' => 'EK-INFO-041',
            'severity' => 'info',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:00Z',
        ]);

        $emitter->emit([
            'error_code' => 'EK-BLOCKER-010',
            'severity' => 'BLOCKER',
            'session_id' => 'sess-1',
            'timestamp' => '2025-01-01T00:00:01Z',
        ]);

        self::assertCount(1, $inner->events());
    }
}

final class RecordingErrorTelemetryEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $events = [];

    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function events(): array
    {
        return $this->events;
    }
}
