<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class NullMonitorTelemetrySink implements MonitorTelemetrySinkInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function emitEvent(string $eventName, array $payload = []): void
    {
    }

    /**
     * @param array<string, string|int> $labels
     */
    public function recordMetric(string $metricName, float|int $value, array $labels = []): void
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
    }
}
