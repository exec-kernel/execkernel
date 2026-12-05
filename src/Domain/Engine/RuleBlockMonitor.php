<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class RuleBlockMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly float $maxBlockRatio=0.3,
        private readonly int $minEvaluations=5,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        private readonly int $windowSize=100,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets);
        self::finite($maxBlockRatio,0,1);self::positive($windowSize);self::positive($minEvaluations,$windowSize);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['navigation.condition.pass','navigation.condition.fail'],true)||!self::identifier($p['rule']??null)||self::edge($p)===null) { return; }
        $labels=$scope+['edge_id'=>self::edge($p),'rule'=>$p['rule']];
        $key=$this->bucket($labels,['samples'=>[],'alerted'=>false]);if ($key===null) { return; }
        $b=&$this->buckets[$key];self::push($b['samples'],$event==='navigation.condition.fail'?1:0,$this->windowSize);
        $n=count($b['samples']);$blocked=array_sum($b['samples']);$ratio=$blocked/$n;
        $this->metric('ek_monitor_rule_block_ratio',$ratio,$labels);
        $high=$n>=$this->minEvaluations&&$ratio>$this->maxBlockRatio;
        if ($high&&!$b['alerted']) {
            $this->alert('EK:monitor.ruleblock.detected',$labels,['block_ratio'=>$ratio,'evaluations'=>$n,'blocks'=>$blocked]);
        }
        $b['alerted']=$high;
    }
}
