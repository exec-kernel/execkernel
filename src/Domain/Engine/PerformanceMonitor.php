<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class PerformanceMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly float $latencyFactor=1.3,
        private readonly int $windowSize=20,
        private readonly float $percentile=0.95,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($windowSize);self::finite($latencyFactor,1);self::finite($percentile,0,1);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['navigation.end','payload.build'],true)) { return; }
        $transition=$event==='navigation.end';
        $v=self::number($p[$transition?'latency_ms':'duration_ms']??null);if ($v===null) { return; }
        $labels=$scope+['type'=>$transition?'transition':'render','edge_id'=>self::edge($p)??'','node_id'=>self::node($p)??''];
        $key=$this->bucket($labels,['samples'=>[],'baseline'=>null]);if ($key===null) { return; }
        $b=&$this->buckets[$key];$b['samples'][]=$v;
        if (count($b['samples'])<$this->windowSize) { return; }
        $value=self::percentile($b['samples'],$this->percentile);
        $b['samples']=[];
        $this->metric('ek_monitor_performance_percentile_ms',$value,$labels+['percentile'=>(string)$this->percentile]);
        if ($b['baseline']!==null&&$b['baseline']>0&&$value>$b['baseline']*$this->latencyFactor) {
            $this->alert('EK:monitor.performance.degraded',$labels,['percentile_ms'=>$value,'baseline_ms'=>$b['baseline']]);
        }
        $b['baseline']=$value;
    }
}
