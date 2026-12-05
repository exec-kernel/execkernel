<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

/** Build a bounded executable scenario from validated, immutable source evidence. */
final class ReplayScenario
{
    public static function fromTrace(
        array $source,
        ReplayMode $mode,
        ?Graph $target = null,
        ?Graph $historicalGraph = null,
        ?int $start = null,
        ?int $end = null,
        array $overrides = [],
        ?string $engineVersion = null,
        ?bool $allowSideEffects = null,
        ?bool $allowWebhooks = null,
    ): ReplayRequest {
        $source = (new DebugReplayExporter())->export($source);
        $session = $source['session'];
        $initial = $session['initial_min_state'];
        $steps = array_map(ReplayEvidence::stepFromArray(...), $session['steps']);
        $original = new ReplayRequest(ReplayMode::STRICT, $initial['node_id'], $initial['context'],
            $initial['timestamp'], $steps, $historicalGraph, $source['graph_code'], $source['flow_id'],
            $source['engine_version'], graphVersion:$source['graph_version'], dslVersion:$source['dsl_version']??null,
            recordedFinal:$session['final'], expectedTerminal:null);
        // Check ALL steps, not only the selected range; optional graph is the
        // original revision, never the target of a comparison.
        ReplayEvidence::reconstruct($original);
        $overrides = ReplayEvidence::map($overrides, 'context_overrides');
        if ($mode->isStrict() && $overrides !== []) ReplayEvidence::reject('strict_context_override');
        if (!$mode->isStrict() && $target === null) ReplayEvidence::reject('graph_missing');
        if ($mode->isStrict() && $target !== null && $target !== $historicalGraph)
            ReplayEvidence::reject('strict_target_not_historical');
        [$first,$last] = self::bounds(count($steps),$start,$end);
        $prefix = array_slice($steps,0,$first);
        $selected = array_slice($steps,$first,$last===null?0:$last-$first+1);
        $before = ReplayEvidence::reconstruct(new ReplayRequest(ReplayMode::STRICT,$initial['node_id'],$initial['context'],
            $initial['timestamp'],$prefix,$historicalGraph,expectedTerminal:null));
        $after = ReplayEvidence::reconstruct(new ReplayRequest(ReplayMode::STRICT,$before['node'],$before['context'],
            $before['timestamp'],$selected,$historicalGraph,expectedTerminal:null,firstStepNumber:$first,
            initialHistory:$before['history']));
        $boundary = ['node_id'=>$after['node'],'context'=>$after['context'],'timestamp'=>$after['timestamp']];
        if (($last === count($steps)-1 || $steps === []) && $session['final'] !== null)
            $boundary = $session['final'] + $boundary;
        $graph = $mode->isStrict() ? $historicalGraph : $target;
        if ($after['terminal'] !== null) $boundary['is_terminal'] = $after['terminal'];
        $uncompared = 0;
        foreach ($selected as $step) {
            foreach ($step->evaluatedConditions ?? [] as $outcome) {
                if ($outcome['edge_id'] !== $step->selectedEdge) ++$uncompared;
            }
        }
        $metadata = [
            'source_kind'=>'debug_trace',
            'source_hash'=>hash('sha256',(new SessionStatePersistenceSerializer())->encode($source)),
            'source_graph_code'=>$source['graph_code'],'source_flow_id'=>$source['flow_id'],'source_graph_version'=>$source['graph_version'],
            'source_dsl_version'=>$source['dsl_version']??null,'source_engine_version'=>$source['engine_version'],
            'window'=>['start_step'=>$first,'end_step'=>$last],
            'source_step_count'=>count($steps),
            'source_evidence_level'=>$historicalGraph===null?'trace_consistency':'graph_consistency',
            'override_keys'=>array_keys($overrides),
            'comparison_scope'=>$mode->isStrict()?'recorded_reconstruction':'selected_edges_and_boundary',
            'uncompared_alternative_outcomes'=>$mode->isStrict()?0:$uncompared,
        ];
        return new ReplayRequest($mode,$before['node'],array_replace($before['context'],$overrides),$before['timestamp'],$selected,
            $graph,$mode->isStrict()?$source['graph_code']:$target->graphCode,
            $mode->isStrict()?$source['flow_id']:$target->graphId,
            $mode->isStrict()?$source['engine_version']:$engineVersion,$allowSideEffects,$allowWebhooks,
            $mode->isStrict()?$source['graph_version']:$target->graphVersion,
            $mode->isStrict()?($source['dsl_version']??null):$target->dslVersion,
            recordedFinal:$boundary,expectedTerminal:null,firstStepNumber:$first,
            initialHistory:$before['history'],createdAt:$initial['timestamp'],lastTransitionAt:$before['timestamp'],
            sourceMetadata:$metadata);
    }

    /** A state export can seed a declared fixed-clock simulation, never a historical baseline. */
    public static function fromStateExport(array $source, Graph $target, ?int $start=null, ?int $end=null,
        array $overrides=[], ?string $engineVersion=null, ?bool $allowSideEffects=null, ?bool $allowWebhooks=null):ReplayRequest
    {
        $source=ReplayEvidence::copy($source,'state_export');
        foreach (['graph_code','graph_version','dsl_version','engine_version','session_id'] as $field)
            ReplayEvidence::token($source[$field]??null,$field);
        if (isset($source['flow_id'])) ReplayEvidence::decimal($source['flow_id'],'flow_id');
        $history=$source['history']??null;
        $context=$source['context']??null;
        if (!is_array($history)||!is_array($context)) ReplayEvidence::reject('state_scenario_missing');
        // State Export's context.values is the documented envelope.
        if (array_key_exists('values',$context)) $context=$context['values'];
        if (!is_array($context)) ReplayEvidence::reject('context_values_invalid');
        $context=ReplayEvidence::map($context,'state_scenario_context');
        $nodes=$history['visited_nodes']??null;$edges=$history['used_edges']??null;
        if (!is_array($nodes)||!array_is_list($nodes)||!is_array($edges)||!array_is_list($edges)
            ||count($nodes)!==count($edges)+1) ReplayEvidence::reject('history_sequence_mismatch');
        foreach ([$nodes,$edges] as $list) foreach ($list as $id) ReplayEvidence::integer($id,'history_id');
        $clock=$source['time_snapshot']??null;
        if (!is_array($clock)||($clock['mode']??null)!=='fixed') ReplayEvidence::reject('fixed_scenario_clock_required');
        $t=ReplayEvidence::timestamp($clock['timestamp']??null,'time_snapshot.timestamp');
        [$first,$last]=self::bounds(count($edges),$start,$end);
        // No historical prefix context or clocks are available. Starting a
        // fixed scenario at an arbitrary intermediate node would fake them.
        if ($first!==0) ReplayEvidence::reject('state_scenario_prefix_unavailable');
        $steps=[];
        for ($i=0;$last!==null&&$i<=$last;++$i) $steps[]=new ReplayStep($i,$nodes[$i],$nodes[$i+1],$edges[$i]);
        $overrides=ReplayEvidence::map($overrides,'context_overrides');
        return new ReplayRequest(ReplayMode::REEVALUATION,$nodes[0],array_replace($context,$overrides),$t,$steps,
            $target,$target->graphCode,$target->graphId,$engineVersion,$allowSideEffects,$allowWebhooks,
            $target->graphVersion,$target->dslVersion,expectedTerminal:null,fixedEvaluationTimestamp:$t,
            sourceMetadata:[
                'source_kind'=>'state_export_scenario',
                'source_hash'=>hash('sha256',(new SessionStatePersistenceSerializer())->encode($source)),
                'source_graph_code'=>$source['graph_code']??null,'source_flow_id'=>isset($source['flow_id'])?ReplayEvidence::decimal($source['flow_id'],'flow_id'):null,'source_graph_version'=>$source['graph_version']??null,
                'source_dsl_version'=>$source['dsl_version']??null,'source_engine_version'=>$source['engine_version']??null,
                'window'=>['start_step'=>$first,'end_step'=>$last],'source_step_count'=>count($edges),
                'override_keys'=>array_keys($overrides),'source_evidence_level'=>'scenario_only',
                'comparison_scope'=>'scenario_path_only','uncompared_alternative_outcomes'=>0,
            ]);
    }

    private static function bounds(int $count,?int $start,?int $end):array
    {
        if ($count===0 && $start===null && $end===null) return [0,null];
        $first=$start??0;$last=$end??$count-1;
        if ($first<0||$last<$first||$last>=$count) ReplayEvidence::reject('step_range_invalid');
        return [$first,$last];
    }
}
