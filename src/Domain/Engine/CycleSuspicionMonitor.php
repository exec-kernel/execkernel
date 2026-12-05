<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class CycleSuspicionMonitor extends BoundedRuntimeMonitor
{
    public function __construct(
        private readonly int $repeatThreshold=1,
        private readonly int $windowSize=8,
        MonitorTelemetrySinkInterface $sink=new NullMonitorTelemetrySink(),
        bool $lightweight=false,
        int $maxSessions=4096,
        int $maxBuckets=256,
    ) {
        parent::__construct($sink,$lightweight,$maxBuckets,$maxSessions);
        self::positive($repeatThreshold);self::positive($windowSize);
        if ($windowSize<4) { throw new \InvalidArgumentException('Cycle pattern window must hold four nodes.'); }
    }

    protected function process(string $event,array $p,array $scope):void
    {
        $sid=$this->sessionKey($scope,$p);if ($sid===null) { return; }
        if (in_array($event,['runtime.session_finished','runtime.session_expired'],true)) { unset($this->sessions[$sid]);return; }
        if ($event!=='navigation.session.updated') { return; }
        $nodes=$p['session']['history']['nodes']??null;
        if (!is_array($nodes)) { return; }
        $tail=array_slice($nodes,-$this->windowSize);
        if (count($tail)<4) { return; }
        foreach ($tail as $node) { if (!is_int($node)) { return; } }
        [$a,$b,$c,$d]=array_slice($tail,-4);
        if ($a!==$c||$b!==$d||$a===$b) { unset($this->sessions[$sid]);return; }
        // Consecutive ABAB observations (possibly shifted BABA), not a
        // global cache of arbitrary patterns or an authoritative cycle.
        $pair=[$a,$b];sort($pair,SORT_NUMERIC);
        $previous=$this->sessions[$sid]??[];
        $count=($previous['pair']??null)===$pair ? min($this->repeatThreshold,($previous['count']??0)+1):1;
        if (!$this->track($sid,['pair'=>$pair,'count'=>$count])) { return; }
        $labels=$scope+['node_a'=>$pair[0],'node_b'=>$pair[1]];
        if ($this->bucket($labels)===null) { return; }
        $this->metric('ek_monitor_cycle_pattern',$count,$labels);
        if ($count===$this->repeatThreshold&&(($previous['pair']??null)!==$pair||($previous['count']??0)<$count)) {
            $this->alert('EK:monitor.cycle.suspected',$scope,['nodes'=>[$a,$b,$c,$d],'repetitions'=>$count]);
        }
    }
}
