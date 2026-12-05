<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\Rules\ContextValueRule;
use ExecKernel\Domain\Engine\Rules\RuleParameterContract;
use ExecKernel\Exception\ConditionException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\GraphValidationWarningRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

/** Conservative proofs of impossible AND conjunctions. Never executes a rule or plugin. */
final class DeadEdgeValidationRule implements GraphValidationRuleInterface, GraphValidationWarningRuleInterface
{
    private array $warnings = [];

    public function __construct(private readonly bool $strict = true) {}

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function validate(RawGraphData $data): void
    {
        $this->warnings=[];
        $byEdge=[];
        foreach ($data->conditions() as $condition) {
            $rule=$condition['rule'] ?? null;
            $edgeId=$condition['edge_id'] ?? null;
            if (!is_int($edgeId) || !in_array($rule,RuleParameterContract::TYPES,true)
                || !is_array($condition['params'] ?? null)) {
                continue;
            }
            try {
                $p=RuleParameterContract::validate($rule,$condition['params']);
            } catch (ConditionException) {
                continue; // parameter diagnostics are the responsibility of the preceding rule
            }
            $byEdge[$edgeId][]=['rule'=>$rule,'params'=>$p];
        }
        foreach ($byEdge as $edgeId=>$conditions) {
            $conflict=$this->findConflict($conditions);
            if ($conflict===null) {
                continue;
            }
            $context=['edge_id'=>$edgeId,'ek_code'=>'EK-GRAPH-040']+$conflict;
            $message=in_array($conflict['range'],['date','time','session_age','weekday','instant'],true)
                ? 'Rangos temporales incompatibles en el edge.'
                : 'Condiciones contradictorias en el edge.';
            if ($this->strict) {
                throw new GraphValidationException($message,$context,'EK-GRAPH-040');
            }
            $this->warnings[]=new GraphValidationWarning($message,$context,'dead_edge');
        }
    }

    private function findConflict(array $conditions): ?array
    {
        $context=[];
        $history=[];
        $days=['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
        $clock=[[0,1439]];
        $bounds=[];
        $dateEvaluator=new DateTimeEvaluator('UTC');

        foreach ($conditions as ['rule'=>$rule,'params'=>$p]) {
            if ($rule==='context_value') {
                $context[$p['key']][]=$p;
            }
            if ($rule==='visited_node' || $rule==='selected_edge') {
                $id=$p[$rule==='visited_node'?'node_id':'edge_id'];
                $flag=$p[$rule==='visited_node'?'must_be_visited':'must_be_used'];
                if (isset($history[$rule][$id]) && $history[$rule][$id]!==$flag) {
                    return ['range'=>'history','rule'=>$rule,'reference_id'=>$id];
                }
                $history[$rule][$id]=$flag;
            }
            if (in_array($rule,['date_range','time_window'],true)) {
                self::bound($bounds,'date',$p['start_date'] ?? null,$p['end_date'] ?? null);
            }
            if (in_array($rule,['time_range','time_window'],true)) {
                $intervals=DateTimeEvaluator::clockIntervals($p['start_time'] ?? null,$p['end_time'] ?? null);
                $next=[];
                foreach ($clock as [$a,$b]) {
                    foreach ($intervals as [$c,$d]) {
                        if (max($a,$c)<=min($b,$d)) {
                            $next[]=[max($a,$c),min($b,$d)];
                        }
                    }
                }
                $clock=$next;
                if ($clock===[]) {
                    return ['range'=>'time'];
                }
            }
            if (in_array($rule,['weekday','time_window'],true) && isset($p['weekdays'])) {
                $days=array_values(array_intersect($days,array_map('strtolower',$p['weekdays'])));
                if ($days===[]) {
                    return ['range'=>'weekday'];
                }
            }
            if ($rule==='session_age' || $rule==='time_window') {
                self::bound($bounds,'session_age',$p['min'] ?? $p['min_session_age'] ?? null,
                    $p['max'] ?? $p['max_session_age'] ?? null);
            }
            if (in_array($rule,['absolute','date_equals','date_before','date_after'],true)) {
                $targets=match($rule) {
                    'absolute'=>$p,
                    'date_equals'=>['equals'=>$p['value']],
                    'date_before'=>['before'=>$p['value']],
                    'date_after'=>['after'=>$p['value']],
                };
                foreach ($targets as $op=>$target) {
                    $civil=DateTimeEvaluator::isValidCalendarDate($target);
                    $value=$civil ? $target : self::explicitInstant($target,$dateEvaluator);
                    if ($value===null) {
                        continue; // local datetime depends on the runtime zone
                    }
                    self::bound($bounds,$civil?'date':'instant:now',
                        $op==='before'?null:$value,$op==='after'?null:$value);
                }
            }
            if ($rule==='time' && in_array($p['operator'],['before','after','between'],true)) {
                $key='instant:'.$p['source'];
                if ($p['operator']==='between') {
                    $low=self::explicitInstant($p['target'][0],$dateEvaluator);
                    $high=self::explicitInstant($p['target'][1],$dateEvaluator);
                    if ($low!==null && $high!==null) {
                        self::bound($bounds,$key,$low,$high);
                    }
                } else {
                    $v=self::explicitInstant($p['target'],$dateEvaluator);
                    if ($v!==null) {
                        self::bound($bounds,$key,$p['operator']==='after'?$v:null,
                            $p['operator']==='before'?$v:null,false,false);
                    }
                }
            }
        }
        foreach ($bounds as $kind=>$bound) {
            if (self::emptyBounds($bound)) {
                return ['range'=>str_starts_with($kind,'instant:')?'instant':$kind,'constraint'=>$kind];
            }
        }
        foreach ($context as $key=>$entries) {
            if ($this->contextImpossible($entries)) {
                return ['range'=>'context','key'=>$key];
            }
        }
        return null;
    }

    /** Epoch or explicitly offset datetime; never guess a runtime timezone. */
    private static function explicitInstant(mixed $value,DateTimeEvaluator $e): ?int
    {
        if (is_int($value) || (is_string($value) &&
            (preg_match('/^-?(?:0|[1-9][0-9]*)$/D',$value)===1
                || preg_match('/[T ].*(?:Z|[+-][0-9]{2}:[0-9]{2})$/D',$value)===1))) {
            return $e->toDateTime($value)?->getTimestamp();
        }
        return null;
    }

    /**
     * Tighten inclusive/exclusive bounds without coercing typed values.
     * A missing bound is not a value.
     */
    private static function bound(array &$all,string $key,int|float|string|null $low,int|float|string|null $high,
        bool $lowInclusive=true,bool $highInclusive=true): void
    {
        $b=$all[$key] ?? [null,null,true,true];
        if ($low!==null) {
            if ($b[0]===null || $low>$b[0]) {
                $b[0]=$low;
                $b[2]=$lowInclusive;
            } elseif ($low===$b[0]) {
                $b[2]=$b[2] && $lowInclusive;
            }
        }
        if ($high!==null) {
            if ($b[1]===null || $high<$b[1]) {
                $b[1]=$high;
                $b[3]=$highInclusive;
            } elseif ($high===$b[1]) {
                $b[3]=$b[3] && $highInclusive;
            }
        }
        $all[$key]=$b;
    }

    private static function emptyBounds(array $b): bool
    {
        return $b[0]!==null && $b[1]!==null
            && ($b[0]>$b[1] || ($b[0]===$b[1] && (!$b[2] || !$b[3])));
    }

    private function contextImpossible(array $entries): bool
    {
        // Absence is a possible state only when every predicate allows it.
        if (array_filter($entries,static fn($p)=>$p['operator']==='not_exists')!==[]) {
            foreach ($entries as $p) {
                if (!ContextValueRule::matches($p['operator'],false,null,$p['value'] ?? null)) {
                    return true;
                }
            }
            return false;
        }

        // Equality or membership gives a finite domain: test each candidate
        // against the exact pure runtime predicate (strict equality preserved).
        $domain=null;
        foreach ($entries as $p) {
            $values=match($p['operator']) {
                '=='=>[$p['value']],
                'in'=>$p['value'],
                default=>null,
            };
            if ($values!==null && ($domain===null || count($values)<count($domain))) {
                $domain=$values;
            }
        }
        if ($domain!==null) {
            foreach ($domain as $value) {
                $possible=true;
                foreach ($entries as $p) {
                    if (!ContextValueRule::matches($p['operator'],true,$value,$p['value'] ?? null)) {
                        $possible=false;
                        break;
                    }
                }
                if ($possible) {
                    return false;
                }
            }
            return true;
        }

        // Numeric bounds: restrict the static proof to exactly representable
        // integer thresholds; do not assume arbitrary PHP numeric coercions.
        $bounds=[];
        $contains=[];
        $notContains=[];
        foreach ($entries as $p) {
            $op=$p['operator'];
            $v=$p['value'] ?? null;
            if (is_int($v) && abs($v)<=9007199254740991) {
                if ($op==='>' || $op==='>=') {
                    self::bound($bounds,'n',$v,null,$op==='>=');
                } elseif ($op==='<' || $op==='<=') {
                    self::bound($bounds,'n',null,$v,true,$op==='<=');
                }
            }
            if ($op==='contains') {
                $contains[]=$v;
            } elseif ($op==='not_contains') {
                $notContains[]=$v;
            }
        }
        if (isset($bounds['n']) && self::emptyBounds($bounds['n'])) {
            return true;
        }
        foreach ($contains as $v) {
            if (in_array($v,$notContains,true)) {
                return true;
            }
        }
        return false;
    }
}
