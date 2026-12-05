<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class InMemoryMonitorTelemetrySink implements MonitorTelemetrySinkInterface
{
    public function __construct(private readonly int $capacity=10000)
    {
        if ($capacity<1||$capacity>100000) { throw new \InvalidArgumentException('Invalid monitor sink capacity.'); }
    }

    /**
     * @var list<array{name: string, payload: array<string, mixed>}>
     */
    private array $events = [];

    /**
     * @var list<array{name: string, value: float|int, labels: array<string, string|int>}>
     */
    private array $metrics = [];

    /**
     * @var list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private array $logs = [];

    /**
     * @param array<string, mixed> $payload
     */
    public function emitEvent(string $eventName, array $payload = []): void
    {
        $this->events[] = [
            'name' => $eventName,
            'payload' => $payload,
        ];
        if (count($this->events)>$this->capacity) { array_shift($this->events); }
    }

    /**
     * @param array<string, string|int> $labels
     */
    public function recordMetric(string $metricName, float|int $value, array $labels = []): void
    {
        $this->metrics[] = [
            'name' => $metricName,
            'value' => $value,
            'labels' => $labels,
        ];
        if (count($this->metrics)>$this->capacity) { array_shift($this->metrics); }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $this->logs[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
        if (count($this->logs)>$this->capacity) { array_shift($this->logs); }
    }

    /**
     * @return list<array{name: string, payload: array<string, mixed>}>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * @return list<array{name: string, value: float|int, labels: array<string, string|int>}>
     */
    public function metrics(): array
    {
        return $this->metrics;
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function logs(): array
    {
        return $this->logs;
    }

    public function reset(): void
    {
        $this->events = [];
        $this->metrics = [];
        $this->logs = [];
    }
}
