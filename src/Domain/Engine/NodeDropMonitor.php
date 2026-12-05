<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** Observed expiry among resolved stays, not evidence of abandonment. */
final class NodeDropMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly int $minVisits=50,
        private readonly float $sensitivity=1.5,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        private readonly int $windowSize=500,
        int $maxBuckets=256,
        int $maxSessions=4096,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets,$maxSessions);
        self::positive($windowSize);self::positive($minVisits,$windowSize);self::finite($sensitivity,1);
    }

    protected function process(string $event,array $p,array $scope):void
    {
        if (!in_array($event,['runtime.session_started','navigation.session.updated','runtime.session_expired','runtime.session_finished'],true)) { return; }
        $sid=$this->sessionKey($scope,$p);if ($sid===null) { return; }
        if ($event==='runtime.session_started') {
            $node=self::node($p);
            if ($node!==null&&($p['payload_type']??null)==='node'&&!isset($this->sessions[$sid])) { $this->track($sid,['node'=>$node]); }
            return;
        }
        $old=$this->sessions[$sid]??null;
        if ($event==='navigation.session.updated') {
            $from=$p['from_node']??null;$to=$p['to_node']??null;
            if (!is_int($from)||!is_int($to)||!is_bool($p['terminal']??null)) { return; }
            unset($this->sessions[$sid]);
            if ($old!==null&&$old['node']===$from) { $this->resolved($scope,$from,0); }
            if (!$p['terminal']) { $this->track($sid,['node'=>$to]); }
            return;
        }
        if ($old===null) { return; }
        $node=self::node($p);
        if ($node===null||$node!==$old['node']) { return; }
        unset($this->sessions[$sid]);
        $this->resolved($scope,$node,$event==='runtime.session_expired'?1:0);
    }

    private function resolved(array $scope,int $node,int $expired):void
    {
        $base=$this->bucket($scope+['scope'=>'baseline'],['samples'=>[]]);
        $labels=$scope+['node_id'=>$node];
        $key=$this->bucket($labels,['samples'=>[],'alerted'=>false]);
        if ($base===null||$key===null) { return; }
        $baseline=&$this->buckets[$base]['samples'];self::push($baseline,$expired,$this->windowSize);
        $b=&$this->buckets[$key];self::push($b['samples'],$expired,$this->windowSize);
        $n=count($b['samples']);$ratio=array_sum($b['samples'])/$n;$average=array_sum($baseline)/count($baseline);
        $this->metric('ek_monitor_node_expiry_ratio',$ratio,$labels);
        $high=$n>=$this->minVisits&&$ratio>$average*$this->sensitivity;
        if ($high&&!$b['alerted']) {
            $this->alert('EK:monitor.node.expiry.high',$labels,['expiry_ratio'=>$ratio,'baseline_ratio'=>$average,'resolved_stays'=>$n]);
        }
        $b['alerted']=$high;
    }
}
