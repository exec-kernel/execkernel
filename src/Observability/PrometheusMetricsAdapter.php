<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use Prometheus\CollectorRegistry;

final class PrometheusMetricsAdapter implements MetricsAdapterInterface
{
    private MetricSeriesBudget $budget;
    /**
     * Create an adapter backed by a Prometheus registry.
     *
     * @param CollectorRegistry $registry Prometheus registry instance.
     * @param string $namespace Namespace prefix for metrics.
     */
    public function __construct(
        private readonly CollectorRegistry $registry,
        private readonly string $namespace = '',
        int $maxSeriesPerMetric=1024,
    ) {
        $this->budget=new MetricSeriesBudget($maxSeriesPerMetric);
    }

    public function droppedSeries():int { return $this->budget->dropped(); }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        if ($amount<0) { return; }
        if (!$this->admit($metricName,$labels)) { return; }
        $counter = $this->registry->getOrRegisterCounter(
            $this->namespace,
            $metricName,
            $metricName,
            array_keys($labels),
        );

        $counter->incBy($amount, array_values($labels));
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
        if (!is_finite($value)||$value<0) { return; }
        if (!$this->admit($metricName,$labels)) { return; }
        $histogram = $this->registry->getOrRegisterHistogram(
            $this->namespace,
            $metricName,
            $metricName,
            array_keys($labels),
        );

        $histogram->observe($value, array_values($labels));
    }

    /**
     * @param array<string, int|float|string> $labels
     */
    public function setGauge(string $metricName, float $value, array $labels = []): void
    {
        if (!is_finite($value)) { return; }
        if (!$this->admit($metricName,$labels)) { return; }
        $gauge = $this->registry->getOrRegisterGauge(
            $this->namespace,
            $metricName,
            $metricName,
            array_keys($labels),
        );

        $gauge->set($value, array_values($labels));
    }
    private function admit(string $metricName,array &$labels):bool
    {
        if (strlen($metricName)>128 || preg_match('/^[A-Za-z_:][A-Za-z0-9_:]*$/D',$metricName)!==1 || count($labels)>16) {
            throw new \InvalidArgumentException('Invalid metric name or label count.');
        }
        ksort($labels);
        foreach ($labels as $key=>$label) {
            if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$key)!==1
                || (!is_int($label)&&!is_float($label)&&!is_string($label))
                || (is_float($label)&&!is_finite($label)) || strlen((string)$label)>256
                || preg_match('//u',(string)$label)!==1) {
                throw new \InvalidArgumentException('Invalid metric label.');
            }
        }
        return $this->budget->admits($metricName,$labels);
    }
}
