<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class ConditionCostMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly ?float $thresholdMs=null,
        private readonly array $percentiles=[0.9,0.95],
        private readonly int $windowSize=100,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($windowSize);self::percentiles($percentiles);
        if ($thresholdMs!==null) { self::finite($thresholdMs); }
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['navigation.condition.pass','navigation.condition.fail'],true)||!self::identifier($p['rule']??null)) { return; }
        $v=self::number($p['duration_ms']??null);if ($v===null) { return; }
        $labels=$scope+['rule'=>$p['rule'],'edge_id'=>self::edge($p)??''];
        $key=$this->bucket($labels,['samples'=>[]]);if ($key===null) { return; }
        $samples=&$this->buckets[$key]['samples'];
        self::push($samples,$v,$this->windowSize);
        $this->metric('ek_monitor_condition_duration_ms',$v,$labels);
        if (!$this->lightweight) {
            foreach ($this->percentiles as $percentile) {
                $this->metric('ek_monitor_condition_percentile_ms',self::percentile($samples,$percentile),$labels+['percentile'=>(string)$percentile]);
            }
        }
        if ($this->thresholdMs!==null&&$v>=$this->thresholdMs) {
            $this->alert('EK:monitor.condition.slow',$labels,['duration_ms'=>$v,'threshold_ms'=>$this->thresholdMs]);
        }
    }

    public function ruleStats():array
    {
        $result=[];
        foreach ($this->buckets as $b) {
            $result[]=$b['labels']+['count'=>count($b['samples']),'total_duration_ms'=>array_sum($b['samples']),
                'max_duration_ms'=>max($b['samples'])];
        }
        return $result;
    }
}
