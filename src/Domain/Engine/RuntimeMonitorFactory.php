<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class RuntimeMonitorFactory
{
    private bool $registered=false;
    public function __construct(
        private readonly FlowEventsDispatcher $dispatcher,
        private readonly array $config = [],
    ) {
    }

    public function registerMonitors(?MonitorTelemetrySinkInterface $sink = null): void
    {
        $monitorsConfig = $this->config['monitors'] ?? [];
        if (!is_array($monitorsConfig)) { throw new \InvalidArgumentException('Invalid monitor configuration.'); }
        if (isset($monitorsConfig['mode'])&&!in_array($monitorsConfig['mode'],['full','lightweight'],true)) {
            throw new \InvalidArgumentException('Invalid monitor mode.');
        }
        $defaultSink = $sink ?? new FlowEventsMonitorTelemetrySink($this->dispatcher);

        if ($this->registered) { return; }
        $this->dispatcher->registerSubscriptions(function()use($monitorsConfig,$defaultSink):void {
            $this->dispatcher->claimMonitorFactory($this);
            $this->registerLatencyMonitor($monitorsConfig, $defaultSink);
            $this->registerHotNodeMonitor($monitorsConfig, $defaultSink);
            $this->registerConditionCostMonitor($monitorsConfig, $defaultSink);
            $this->registerCycleSuspicionMonitor($monitorsConfig, $defaultSink);
            $this->registerThroughputMonitor($monitorsConfig, $defaultSink);
            $this->registerErrorRateMonitor($monitorsConfig, $defaultSink);
            $this->registerNodeDropMonitor($monitorsConfig, $defaultSink);
            $this->registerRuleBlockMonitor($monitorsConfig, $defaultSink);
            $this->registerConversionDiveMonitor($monitorsConfig, $defaultSink);
            $this->registerCycleStormMonitor($monitorsConfig, $defaultSink);
            $this->registerPerformanceMonitor($monitorsConfig, $defaultSink);
            $this->registerRulePressureMonitor($monitorsConfig, $defaultSink);
        });
        $this->registered=true;
    }

    private function registerLatencyMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['latency'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $lightweight = $this->isLightweight($monitorsConfig, 'latency');
        $percentiles = $lightweight ? [] : ($config['percentiles'] ?? [0.9, 0.95, 0.99]);

        $this->dispatcher->addMonitor(new LatencyMonitor(
            thresholdMs: $this->floatOrNull($config['threshold_ms'] ?? null),
            percentiles: $percentiles,
            windowSize: $this->integer($config['window_size'] ?? 50),
            spikeFactor: $this->floatOrNull($config['spike_factor'] ?? 1.5),
            sink: $sink,
            lightweight: $lightweight,
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerHotNodeMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['hot_nodes'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new HotNodeMonitor(
            hotThreshold: $this->intOrNull($config['threshold'] ?? $config['hot_threshold'] ?? null),
            windowSeconds: $this->integer($config['window'] ?? 300),
            maxSamples: $this->integer($config['max_samples'] ?? 500),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'hot_nodes'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerConditionCostMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['condition_cost'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $lightweight = $this->isLightweight($monitorsConfig, 'condition_cost');
        $percentiles = $lightweight ? [] : ($config['percentiles'] ?? [0.9, 0.95]);

        $this->dispatcher->addMonitor(new ConditionCostMonitor(
            thresholdMs: $this->floatOrNull($config['threshold_ms'] ?? null),
            percentiles: $percentiles,
            windowSize: $this->integer($config['window_size'] ?? 100),
            sink: $sink,
            lightweight: $lightweight,
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerCycleSuspicionMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['cycle_suspicion'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new CycleSuspicionMonitor(
            repeatThreshold: $this->integer($config['repeat_threshold'] ?? 1),
            windowSize: $this->integer($config['window_size'] ?? 8),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'cycle_suspicion'),
            maxSessions: $this->integer($config['max_sessions'] ?? $monitorsConfig['max_sessions'] ?? 4096),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerThroughputMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['throughput'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new ThroughputMonitor(
            intervalSeconds: $this->integer($config['interval'] ?? 60),
            thresholdCount: $this->intOrNull($config['threshold'] ?? $config['threshold_count'] ?? null),
            eventNames: $this->stringArray($config['events'] ?? ['start', 'choose']),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'throughput'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerErrorRateMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['error_rate'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new ErrorRateMonitor(
            thresholdRate: $this->floatOrNull($config['threshold'] ?? 0.05),
            minSamples: $this->integer($config['min_samples'] ?? 1),
            countedEvents: $this->stringArray($config['events'] ?? ['start', 'choose']),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'error_rate'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            windowSize: $this->integer($config['window_size'] ?? 100),
        ));
    }

    private function registerNodeDropMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['NodeDropAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new NodeDropMonitor(
            minVisits: $this->integer($config['min_visits'] ?? 50),
            sensitivity: $this->floatOrNull($config['sensitivity'] ?? 1.5),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'NodeDropAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            maxSessions: $this->integer($config['max_sessions'] ?? $monitorsConfig['max_sessions'] ?? 4096),
            windowSize: $this->integer($config['window_size'] ?? 500),
        ));
    }

    private function registerRuleBlockMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['RuleBlockAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new RuleBlockMonitor(
            maxBlockRatio: $this->floatOrNull($config['max_block_ratio'] ?? 0.3),
            minEvaluations: $this->integer($config['min_evaluations'] ?? 5),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'RuleBlockAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            windowSize: $this->integer($config['window_size'] ?? 100),
        ));
    }

    private function registerConversionDiveMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['ConversionDiveAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new ConversionDiveMonitor(
            windowSize: $this->integer($config['window_size'] ?? $config['min_sessions'] ?? 50),
            sensitivity: $this->floatOrNull($config['sensitivity'] ?? 0.7),
            baselineRate: $this->floatOrNull($config['baseline_rate'] ?? null),
            maxHistory: $this->integer($config['max_history'] ?? 10),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'ConversionDiveAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            maxSessions: $this->integer($config['max_sessions'] ?? $monitorsConfig['max_sessions'] ?? 4096),
        ));
    }

    private function registerCycleStormMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['CycleStormAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new CycleStormMonitor(
            thresholdCount: $this->integer($config['threshold'] ?? $config['trigger_threshold'] ?? 5),
            windowSeconds: $this->integer($config['window_seconds'] ?? 3600),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'CycleStormAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            maxSamples: $this->integer($config['max_samples'] ?? 1000),
        ));
    }

    private function registerPerformanceMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['PerformanceAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new PerformanceMonitor(
            latencyFactor: $this->floatOrNull($config['latency_factor'] ?? 1.3),
            windowSize: $this->integer($config['window_size'] ?? 20),
            percentile: $this->floatOrNull($config['percentile'] ?? 0.95),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'PerformanceAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
        ));
    }

    private function registerRulePressureMonitor(array $monitorsConfig, MonitorTelemetrySinkInterface $sink): void
    {
        $config = $monitorsConfig['RulePressureAgent'] ?? [];
        if (!$this->isEnabled($config)) {
            return;
        }

        $this->dispatcher->addMonitor(new RulePressureMonitor(
            maxAverageRules: $this->floatOrNull($config['max_avg_rules_per_edge'] ?? 5.0),
            minSamples: $this->integer($config['min_samples'] ?? 3),
            sink: $sink,
            lightweight: $this->isLightweight($monitorsConfig, 'RulePressureAgent'),
            maxBuckets: $this->integer($config['max_buckets'] ?? $monitorsConfig['max_buckets'] ?? 256),
            windowSize: $this->integer($config['window_size'] ?? 100),
        ));
    }

    private function isEnabled(mixed $config): bool
    {
        if (!is_array($config)) { throw new \InvalidArgumentException('Invalid monitor definition.'); }

        if (!array_key_exists('enabled', $config)) {
            return false;
        }

        if (!is_bool($config['enabled'])) { throw new \InvalidArgumentException('Monitor enabled must be boolean.'); }
        return $config['enabled'];
    }

    private function isLightweight(array $monitorsConfig,string $monitorKey):bool
    {
        $mode=$monitorsConfig[$monitorKey]['mode']??$monitorsConfig['mode']??'full';
        if (!in_array($mode,['full','lightweight'],true)) { throw new \InvalidArgumentException('Invalid monitor mode.'); }
        return $mode==='lightweight';
    }

    private function integer(mixed $value):int
    {
        if (!is_int($value)) { throw new \InvalidArgumentException('Monitor integer option must be int.'); }
        return $value;
    }

    private function floatOrNull(mixed $value):?float
    {
        if ($value===null) { return null; }
        if ((!is_int($value)&&!is_float($value))||!is_finite((float)$value)) {
            throw new \InvalidArgumentException('Monitor numeric option must be finite.');
        }
        return (float)$value;
    }

    private function intOrNull(mixed $value):?int
    {
        return $value===null?null:$this->integer($value);
    }

    private function stringArray(mixed $value):array
    {
        if (!is_array($value)||!array_is_list($value)) { throw new \InvalidArgumentException('Invalid monitor operation list.'); }
        foreach ($value as $item) {
            if (!is_string($item)||$item==='') { throw new \InvalidArgumentException('Invalid monitor operation kind.'); }
        }
        return $value;
    }
}
