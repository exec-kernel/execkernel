<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

use ExecKernel\Domain\Graph\Graph;

/** Bounded deterministic DFS of structural edge-unique paths, not runtime sessions. */
final class Simulator
{
    public const DEFAULT_MAX_WORK=100_000;
    public const MAX_WORK=1_000_000;
    public const MAX_PATHS=1_000_000;
    private const DEFAULT_ABANDONMENT_THRESHOLD=0.5;

    public function simulate(Graph $graph,int $maxPaths=1000,
        float $abandonmentThreshold=self::DEFAULT_ABANDONMENT_THRESHOLD,
        int $maxWork=self::DEFAULT_MAX_WORK): array
    {
        if ($maxPaths<1 || $maxPaths>self::MAX_PATHS || $maxWork<1 || $maxWork>self::MAX_WORK
            || !is_finite($abandonmentThreshold) || $abandonmentThreshold<0 || $abandonmentThreshold>1) {
            throw new \InvalidArgumentException('Invalid structural simulation bounds.');
        }
        $nodes=array_fill_keys(array_keys($graph->nodesById),0);
        $edges=array_fill_keys(array_keys($graph->edgesById),0);
        $terminalHits=[];$abandonmentHits=[];$used=[];
        $paths=0;$work=1;$stopReason=null;
        // Cursor per frame; only one mutable visited-edge set for the
        // current path. No recursion or copies of all prefixes in a queue.
        $stack=[['node'=>$graph->rootNodeId,'cursor'=>0,'incoming'=>null,'advanced'=>false]];
        ++$nodes[$graph->rootNodeId];
        while ($stack!==[]) {
            $i=count($stack)-1;
            $id=$stack[$i]['node'];
            $outgoing=$graph->edgesFrom[$id]??[];
            $terminal=$graph->nodesById[$id]->isTerminal;
            if ($terminal || $stack[$i]['cursor']>=count($outgoing)) {
                if ($terminal) {
                    $terminalHits[$id]=($terminalHits[$id]??0)+1;
                    ++$paths;
                } elseif (!$stack[$i]['advanced']) {
                    $abandonmentHits[$id]=($abandonmentHits[$id]??0)+1;
                    ++$paths;
                }
                $frame=array_pop($stack);
                if ($frame['incoming']!==null) unset($used[$frame['incoming']]);
                continue;
            }
            // Graph stores list-valued adjacency in declared order.
            if ($work >= $maxWork) { $stopReason='max_work'; break; }
            $edge=$outgoing[$stack[$i]['cursor']++];
            ++$work; // every inspected edge, including already-used edges
            if (isset($used[$edge->id])) continue;
            // Only mark the run partial if an actual unexplored branch exists.
            if ($paths >= $maxPaths) { $stopReason='max_paths'; break; }
            if ($work >= $maxWork) { $stopReason='max_work'; break; }
            ++$work; // entry of the child frame
            $stack[$i]['advanced']=true;
            $used[$edge->id]=true;
            ++$edges[$edge->id];
            ++$nodes[$edge->toNode];
            $stack[]=['node'=>$edge->toNode,'cursor'=>0,'incoming'=>$edge->id,'advanced'=>false];
        }
        $complete=$stopReason===null;
        $findings=[];$terminationRates=[];$abandonmentRates=[];
        if (!$complete) {
            $findings[]=['code'=>OptimizerReport::CODE_DYN_INCOMPLETE,
                'severity'=>OptimizerReport::SEVERITY_INFO,
                'message'=>'Structural exploration stopped at a configured bound; coverage and rates are partial.',
                'stop_reason'=>$stopReason,'paths'=>$paths,'work'=>$work];
        }
        foreach ($nodes as $nodeId=>$count) {
            // Unvisited in a truncated DFS is not evidence of unreachable.
            if ($complete && $count===0) {
                $findings[]=['code'=>OptimizerReport::CODE_DYN_NODE_UNREACHED,
                    'severity'=>OptimizerReport::SEVERITY_INFO,'message'=>sprintf('Node %d was not reached in complete structural exploration.',$nodeId),
                    'nodeId'=>$nodeId];
            }
            $terminal=$terminalHits[$nodeId]??0;
            $dead=$abandonmentHits[$nodeId]??0;
            $terminationRates[$nodeId]=$count>0?$terminal/$count:0.0;
            $abandonmentRates[$nodeId]=$count>0?$dead/$count:0.0;
            if ($complete && $abandonmentRates[$nodeId]>$abandonmentThreshold) {
                $findings[]=['code'=>OptimizerReport::CODE_DYN_HIGH_ABANDONMENT,
                    'severity'=>OptimizerReport::SEVERITY_WARNING,
                    'message'=>sprintf('Node %d has a high structural dead-end occurrence ratio (%.2f%%); not observed user abandonment.',
                        $nodeId,$abandonmentRates[$nodeId]*100),
                    'nodeId'=>$nodeId,'abandonment_rate'=>$abandonmentRates[$nodeId],
                    'abandonment_hits'=>$dead,'node_visits'=>$count];
            }
        }
        return [
            'analysis_kind'=>'structural_edge_unique_paths','complete'=>$complete,'stop_reason'=>$stopReason,
            'max_paths'=>$maxPaths,'max_work'=>$maxWork,'work'=>$work,
            'rules_evaluated'=>false,'user_probabilities'=>false,
            'paths'=>$paths,'node_visits'=>$nodes,'edge_visits'=>$edges,
            'terminal_hits'=>$terminalHits,'termination_rates'=>$terminationRates,
            'abandonment_hits'=>$abandonmentHits,'abandonment_rates'=>$abandonmentRates,
            'findings'=>$findings,
        ];
    }
}
