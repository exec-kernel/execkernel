<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

use ExecKernel\Domain\Engine\Rules\RuleParameterContract;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ConditionException;
use ExecKernel\Exception\TemporalValidationException;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Validation\Rules\DeadEdgeValidationRule;

/** Diagnostic mapping of the canonical validation; never runs handlers. */
final class RulesInspector
{
    public function inspect(Graph $graph): array
    {
        $findings=[];
        $rows=[];
        foreach ($graph->conditionsByEdge as $edgeId=>$conditions) {
            $seen=[];
            foreach ($conditions as $index=>$condition) {
                $rule=$condition->rule;
                $context=['edgeId'=>$edgeId,'conditionIndex'=>$index,'rule'=>$rule];
                if (!in_array($rule,RuleParameterContract::TYPES,true) || $rule==='custom_rule') {
                    // Custom/external semantics belong to their registered implementation.
                    // Validate built-in custom_rule parameters below, but never execute it.
                    if ($rule!=='custom_rule') {
                        $findings[]=$this->finding(OptimizerReport::CODE_SEM_UNANALYZED_RULE,
                            OptimizerReport::SEVERITY_INFO,'External rule semantics not analyzed.',$context);
                        continue;
                    }
                }
                try {
                    $params=RuleParameterContract::validate($rule,$condition->params);
                } catch (ConditionException $e) {
                    $reason=$e->context['reason']??null;
                    $inverted=$e instanceof TemporalValidationException
                        && in_array($reason,['date_range_inconsistent','time_window_inconsistent','session_age_inconsistent','inverted_range'],true);
                    $findings[]=$this->finding(
                        $inverted?OptimizerReport::CODE_SEM_TIME_RULE_INVERTED:OptimizerReport::CODE_SEM_INVALID_PARAMETERS,
                        OptimizerReport::SEVERITY_ERROR,$e->getMessage(),
                        $context+['ek_code'=>$e->ekCode,'details'=>$e->context]);
                    continue;
                }
                if ($rule==='custom_rule') {
                    $findings[]=$this->finding(OptimizerReport::CODE_SEM_UNANALYZED_RULE,
                        OptimizerReport::SEVERITY_INFO,'Custom rule handler not executed or analyzed.',$context);
                    continue;
                }
                // Canonical aliases, preserve nested list/array order and types.
                $signatureParams=$params;
                ksort($signatureParams);
                $signature=serialize([$rule,$signatureParams,$condition->version]);
                if (isset($seen[$signature])) {
                    $findings[]=$this->finding(OptimizerReport::CODE_SEM_DUPLICATE_RULE,
                        OptimizerReport::SEVERITY_INFO,'Repeated identical built-in condition.',$context+['firstConditionIndex'=>$seen[$signature]]);
                } else {
                    $seen[$signature]=$index;
                }
                if ($rule==='context_value' && $params['operator']==='in' && $params['value']===[]) {
                    // Existing single-condition warning. Analyze other conditions
                    // independently so a separate contradiction is not hidden.
                    $findings[]=$this->finding(OptimizerReport::CODE_SEM_IMPOSSIBLE_CONDITION,
                        OptimizerReport::SEVERITY_WARNING,'Empty membership list cannot match.',$context);
                    continue;
                }
                $rows[]=['edge_id'=>$edgeId,'rule'=>$rule,'params'=>$params];
            }
        }
        $data=new RawGraphData($graph->graphCode,$graph->rootNodeId,[],[],[],[],[],$rows);
        $proof=new DeadEdgeValidationRule(false);
        $proof->validate($data);
        foreach ($proof->warnings() as $warning) {
            $details=$warning->context;
            $findings[]=$this->finding(OptimizerReport::CODE_SEM_CONTRADICTORY_RULES,
                OptimizerReport::SEVERITY_FATAL,'Conditions on this edge are provably incompatible; this does not prove its source node is blocked.',
                ['edgeId'=>$details['edge_id'],'ek_code'=>$details['ek_code'],'proof'=>$details]);
        }
        return $findings;
    }

    private function finding(string $code,string $severity,string $message,array $context): array
    {
        return ['code'=>$code,'severity'=>$severity,'message'=>$message]+$context;
    }
}
