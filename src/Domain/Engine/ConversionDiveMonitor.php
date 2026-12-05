<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** Completion share among locally observed starts with a resolved outcome. */
final class ConversionDiveMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly int $windowSize=50,
        private readonly float $sensitivity=0.7,
        private readonly ?float $baselineRate=null,
        private readonly int $maxHistory=10,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
        int $maxSessions=4096,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets,$maxSessions);
        self::positive($windowSize);self::positive($maxHistory,1000);self::finite($sensitivity,0,1);
        if ($baselineRate!==null) { self::finite($baselineRate,0,1); }
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['runtime.session_started','runtime.session_finished','runtime.session_expired'],true)) { return; }
        $sid=$this->sessionKey($scope,$p);if ($sid===null) { return; }
        if ($event==='runtime.session_started') {
            if (!isset($this->sessions[$sid])) { $this->track($sid,['observed'=>true]); }
            return;
        }
        if (!isset($this->sessions[$sid])) { return; }
        unset($this->sessions[$sid]);
        $key=$this->bucket($scope,['samples'=>[],'history'=>[]]);if ($key===null) { return; }
        $b=&$this->buckets[$key];$b['samples'][]=$event==='runtime.session_finished'?1:0;
        if (count($b['samples'])<$this->windowSize) { return; }
        $completed=array_sum($b['samples']);$ratio=$completed/count($b['samples']);$b['samples']=[];
        $baseline=$this->baselineRate??($b['history']!==[]?array_sum($b['history'])/count($b['history']):null);
        $this->metric('ek_monitor_observed_completion_ratio',$ratio,$scope);
        if ($baseline!==null&&$ratio<$baseline*$this->sensitivity) {
            $this->alert('EK:monitor.conversion.dive',$scope,['observed_completion_ratio'=>$ratio,'baseline_rate'=>$baseline,
                'resolved_starts'=>$this->windowSize,'completed'=>$completed]);
        }
        self::push($b['history'],$ratio,$this->maxHistory);
    }
}
