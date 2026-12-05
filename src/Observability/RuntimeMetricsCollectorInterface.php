<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface RuntimeMetricsCollectorInterface extends MetricsAdapterInterface
{
    /**
     * @param array<string, int|float|string> $labels
     */
    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void;

    /**
     * @param array<string, int|float|string> $labels
     */
    public function observeHistogram(string $metricName, float $value, array $labels = []): void;

    /**
     * @param array<string, int|float|string> $labels
     */
    public function setGauge(string $metricName, float $value, array $labels = []): void;
}
