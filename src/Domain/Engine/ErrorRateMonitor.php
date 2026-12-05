<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class ErrorRateMonitor extends BoundedRuntimeMonitor
{
    private array $operations;
    public function __construct(
        private readonly float $thresholdRate=0.05,
        private readonly int $minSamples=1,
        array $countedEvents=['start','choose'],
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        private readonly int $windowSize=100,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::finite($thresholdRate,0,1);self::positive($windowSize);self::positive($minSamples,$windowSize);
        $this->operations=ThroughputMonitor::operations($countedEvents);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if ($event!=='runtime.operation.outcome'||!is_string($p['operation_kind']??null)||!isset($this->operations[$p['operation_kind']])
            ||!is_bool($p['success']??null)) { return; }
        $key=$this->bucket($scope,['samples'=>[],'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];self::push($b['samples'],$p['success']?0:1,$this->windowSize);
        $n=count($b['samples']);$errors=array_sum($b['samples']);$rate=$errors/$n;
        if ($n<$this->minSamples) { return; }
        $this->metric('ek_monitor_error_rate',$rate,$scope);
        $high=$rate>=$this->thresholdRate&&$errors>0;
        if ($high&&!$b['alerted']) {
            $this->alert('EK:monitor.error.rate.high',$scope,['error_rate'=>$rate,'error_count'=>$errors,'total_count'=>$n]);
        }
        $b['alerted']=$high;
    }

    public function stats():array
    {
        return array_values(array_map(fn($b)=>$b['labels']+['total_count'=>count($b['samples']),
            'error_count'=>array_sum($b['samples']),'error_rate'=>array_sum($b['samples'])/count($b['samples'])],$this->buckets));
    }
}
