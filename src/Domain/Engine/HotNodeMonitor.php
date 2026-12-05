<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class HotNodeMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly ?int $hotThreshold=null,
        private readonly int $windowSeconds=300,
        private readonly int $maxSamples=500,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($windowSeconds,86400);self::positive($maxSamples);
        if ($hotThreshold!==null) { self::positive($hotThreshold,$maxSamples); }
    }

    protected function process(string $event,array $p,array $scope):void
    {
        $node=match($event) {
            'runtime.session_started'=>self::node($p),
            'navigation.session.updated'=>is_int($p['to_node']??null)?$p['to_node']:null,
            default=>null,
        };
        $time=$p['timestamp']??null;
        if ($node===null||!is_int($time)) { return; }
        $labels=$scope+['node_id'=>$node];
        $key=$this->bucket($labels,['samples'=>[],'last'=>null,'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];
        if ($b['last']!==null&&$time<$b['last']) { $this->drop();return; }
        $b['last']=$time;
        $b['samples']=array_values(array_filter($b['samples'],fn($at)=>$time-$at<$this->windowSeconds));
        if ($this->hotThreshold!==null&&count($b['samples'])<$this->hotThreshold) { $b['alerted']=false; }
        self::push($b['samples'],$time,$this->maxSamples);
        $count=count($b['samples']);
        $this->metric('ek_monitor_node_heat_score',$count,$labels);
        if ($this->hotThreshold!==null&&$count>=$this->hotThreshold&&!$b['alerted']) {
            $this->alert('EK:monitor.hotnode.detected',$labels,['visits'=>$count,'window_seconds'=>$this->windowSeconds]);$b['alerted']=true;
        }
    }

    public function visitCounts():array
    {
        return array_values(array_map(fn($b)=>$b['labels']+['visits'=>count($b['samples'])],$this->buckets));
    }
}
