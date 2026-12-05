<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class LatencyMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly ?float $thresholdMs=null,
        private readonly array $percentiles=[0.9,0.95,0.99],
        private readonly int $windowSize=50,
        private readonly float $spikeFactor=1.5,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($windowSize);self::percentiles($percentiles);self::finite($spikeFactor,1);
        if ($thresholdMs!==null) { self::finite($thresholdMs); }
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['navigation.end','payload.build'],true)) { return; }
        $v=self::number($p[$event==='navigation.end'?'latency_ms':'duration_ms'] ?? null);
        if ($v===null) { return; }
        $labels=$scope+['event'=>$event,'node_id'=>self::node($p) ?? '', 'edge_id'=>self::edge($p) ?? ''];
        $key=$this->bucket($labels,['samples'=>[]]);if ($key===null) { return; }
        $samples=&$this->buckets[$key]['samples'];
        $baseline=$samples!==[]?array_sum($samples)/count($samples):null;
        self::push($samples,$v,$this->windowSize);
        $this->metric('ek_monitor_latency_ms',$v,$labels);
        if (!$this->lightweight) {
            foreach ($this->percentiles as $percentile) {
                $this->metric('ek_monitor_latency_percentile_ms',self::percentile($samples,$percentile),$labels+['percentile'=>(string)$percentile]);
            }
        }
        if ($this->thresholdMs!==null&&$v>=$this->thresholdMs) {
            $this->alert('EK:monitor.latency.high',$labels,['latency_ms'=>$v,'threshold_ms'=>$this->thresholdMs]);
        }
        if ($baseline!==null&&$baseline>0&&$v>$baseline*$this->spikeFactor) {
            $this->alert('EK:monitor.latency.spike',$labels,['latency_ms'=>$v,'baseline_ms'=>$baseline]);
        }
    }
}
