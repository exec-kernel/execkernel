<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class ThroughputMonitor extends BoundedRuntimeMonitor
{
    private array $operations;
    public function __construct(
        private readonly int $intervalSeconds=60,
        private readonly ?int $thresholdCount=null,
        array $eventNames=['start','choose'],
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::positive($intervalSeconds,86400);
        if ($thresholdCount!==null) { self::positive($thresholdCount,PHP_INT_MAX); }
        $this->operations=self::operations($eventNames);
    }

    public static function operations(array $names):array
    {
        $result=[];
        foreach ($names as $name) {
            if (!is_string($name)||!in_array($name,['start','choose','resume','preview','navigate','evaluate','session_check'],true)) {
                throw new \InvalidArgumentException('Unknown observed operation kind.');
            }
            $result[$name]=true;
        }
        if ($result===[]) { throw new \InvalidArgumentException('No observed operations configured.'); }
        return $result;
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if ($event!=='runtime.operation.outcome'||!is_string($p['operation_kind']??null)||!isset($this->operations[$p['operation_kind']])
            ||!is_bool($p['success']??null)||!is_int($p['timestamp']??null)) { return; }
        $time=$p['timestamp'];$key=$this->bucket($scope,['start'=>$time,'last'=>$time,'count'=>0,'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];if ($time<$b['last']) { $this->drop();return; }
        if ($time-$b['start']>=$this->intervalSeconds) { $b['start']=$time;$b['count']=0;$b['alerted']=false; }
        $b['last']=$time;if ($b['count']<PHP_INT_MAX) { ++$b['count']; }
        // Count / configured interval, not a rate extrapolated from a
        // potentially zero-length elapsed interval.
        $rate=$b['count']/$this->intervalSeconds;
        $this->metric('ek_monitor_throughput_per_sec',$rate,$scope);
        if ($this->thresholdCount!==null&&$b['count']>=$this->thresholdCount&&!$b['alerted']) {
            $this->alert('EK:monitor.throughput.high',$scope,['count'=>$b['count'],'interval_seconds'=>$this->intervalSeconds]);$b['alerted']=true;
        }
    }

    public function currentWindow():array { return array_values($this->buckets); }
}
