<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class NullRuntimeMetricsCollector implements RuntimeMetricsCollectorInterface
{
    /**
     * Ignore counter increments in the null collector.
     *
     * @param string $metricName Metric identifier.
     * @param array<string, int|float|string> $labels Metric labels.
     * @param int $amount Amount to increment.
     */
    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        // Intentionally noop.
    }

    /**
     * Ignore histogram observations in the null collector.
     *
     * @param string $metricName Metric identifier.
     * @param float $value Observed value.
     * @param array<string, int|float|string> $labels Metric labels.
     */
    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
        // Intentionally noop.
    }

    /**
     * Ignore gauge updates in the null collector.
     *
     * @param string $metricName Metric identifier.
     * @param float $value Gauge value.
     * @param array<string, int|float|string> $labels Metric labels.
     */
    public function setGauge(string $metricName, float $value, array $labels = []): void
    {
        // Intentionally noop.
    }
}
