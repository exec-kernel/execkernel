<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class CycleStormMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly int $thresholdCount=5,
        private readonly int $windowSeconds=3600,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        private readonly int $maxSamples=1000,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($maxSamples);self::positive($thresholdCount,$maxSamples);self::positive($windowSeconds,86400);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if ($event!=='navigation.cycle.detected'||!is_int($p['timestamp']??null)) { return; }
        $time=$p['timestamp'];$key=$this->bucket($scope,['samples'=>[],'last'=>null,'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];
        if ($b['last']!==null&&$time<$b['last']) { $this->drop();return; }
        $b['last']=$time;$b['samples']=array_values(array_filter($b['samples'],fn($at)=>$time-$at<$this->windowSeconds));
        if (count($b['samples'])<$this->thresholdCount) { $b['alerted']=false; }
        self::push($b['samples'],$time,$this->maxSamples);$count=count($b['samples']);
        $this->metric('ek_monitor_cycle_window_count',$count,$scope);
        if ($count>=$this->thresholdCount&&!$b['alerted']) {
            $this->alert('EK:monitor.cyclestorm.detected',$scope,['edge_id'=>self::edge($p),'cycles'=>$count,'window_seconds'=>$this->windowSeconds]);
            $b['alerted']=true;
        }
    }
}
