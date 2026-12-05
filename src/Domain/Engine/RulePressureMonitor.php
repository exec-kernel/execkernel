<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class RulePressureMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly float $maxAverageRules=5.0,
        private readonly int $minSamples=3,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        private readonly int $windowSize=100,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::finite($maxAverageRules);self::positive($windowSize);self::positive($minSamples,$windowSize);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if ($event!=='navigation.conditions.start'||self::edge($p)===null
            ||!is_int($p['conditions_total']??null)||$p['conditions_total']<0) { return; }
        // Declared conditions in the attempted edge, not the number of rules
        // reached before a short circuit. Never reconstruct by interleaved events.
        $labels=$scope+['edge_id'=>self::edge($p)];
        $key=$this->bucket($labels,['samples'=>[],'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];self::push($b['samples'],$p['conditions_total'],$this->windowSize);
        $n=count($b['samples']);$avg=array_sum($b['samples'])/$n;
        $this->metric('ek_monitor_declared_conditions_per_edge',$avg,$labels);
        $high=$n>=$this->minSamples&&$avg>$this->maxAverageRules;
        if ($high&&!$b['alerted']) {
            $this->alert('EK:monitor.rulepressure.detected',$labels,['average_declared_conditions'=>$avg,'samples'=>$n]);
        }
        $b['alerted']=$high;
    }
}
