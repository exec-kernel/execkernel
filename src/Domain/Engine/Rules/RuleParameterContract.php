<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use Cron\CronExpression;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\TemporalValidationException;

/** Pure contract shared by the loader, preview and actual rule evaluation. */
final class RuleParameterContract
{
    public const TYPES = [
        'visited_node','selected_edge','context_value','custom_rule','time_window',
        'session_age','date_equals','date_before','date_after','date_range',
        'time_range','weekday','absolute','cron','time',
    ];

    private const CONTEXT_OPERATORS = [
        'exists','not_exists','==','!=','>','>=','<','<=','in','not_in','contains','not_contains',
    ];

    /** Canonical local copy for checking/analysis; never rewrite Graph.params. */
    public static function validate(string $rule, array $p, ?DateTimeEvaluator $evaluator = null): array
    {
        if (!in_array($rule,self::TYPES,true)) {
            return $p; // registered external rules own their parameter schema
        }

        $aliases = match ($rule) {
            'visited_node'=>['node_id'=>['nodeId'],'must_be_visited'=>['mustBeVisited','expected']],
            'selected_edge'=>['edge_id'=>['edgeId'],'must_be_used'=>['mustBeUsed','expected']],
            'context_value'=>['operator'=>['op']],
            'session_age'=>['min'=>['min_session_age'],'max'=>['max_session_age']],
            'date_equals','date_before','date_after'=>['value'=>['date','datetime']],
            default=>[],
        };
        foreach ($aliases as $key=>$names) {
            foreach ($names as $name) {
                if (!array_key_exists($name,$p)) {
                    continue;
                }
                if (array_key_exists($key,$p) && $p[$key] !== $p[$name]) {
                    self::invalid($rule,$key,'conflicting_aliases');
                }
                $p[$key]=$p[$name];
                unset($p[$name]);
            }
        }
        $allowed = match ($rule) {
            'visited_node'=>['node_id','must_be_visited'],
            'selected_edge'=>['edge_id','must_be_used'],
            'context_value'=>['key','operator','value'],
            'custom_rule'=>['handler','args','sandbox_context'],
            'date_equals','date_before','date_after'=>['value'],
            'absolute'=>['after','before','equals'],
            'date_range'=>['start_date','end_date'],
            'time_range'=>['start_time','end_time'],
            'weekday'=>['weekdays'],
            'session_age'=>['min','max'],
            'time_window'=>['start_date','end_date','start_time','end_time','weekdays','min_session_age','max_session_age','window_id'],
            'time'=>['operator','source','target'],
            'cron'=>['expression'],
        };
        foreach (array_keys($p) as $key) {
            if (!in_array($key,$allowed,true)) {
                self::invalid($rule,(string)$key,'unknown_parameter');
            }
        }

        if ($rule === 'visited_node' || $rule === 'selected_edge') {
            $key=$rule === 'visited_node' ? 'node_id':'edge_id';
            $flag=$rule === 'visited_node' ? 'must_be_visited':'must_be_used';
            if (!is_int($p[$key] ?? null)) {
                self::invalid($rule,$key);
            }
            if (array_key_exists($flag,$p) && !is_bool($p[$flag])) {
                self::invalid($rule,$flag);
            }
            $p[$flag] ??= true;
            return $p;
        }
        if ($rule === 'context_value') {
            self::nonempty($rule,'key',$p['key'] ?? null);
            $op=$p['operator'] ?? null;
            if (!in_array($op,self::CONTEXT_OPERATORS,true)) {
                self::invalid($rule,'operator');
            }
            if (!in_array($op,['exists','not_exists'],true) && !array_key_exists('value',$p)) {
                self::invalid($rule,'value','missing_parameter');
            }
            $value=$p['value'] ?? null;
            if (in_array($op,['>','>=','<','<='],true) && !self::finiteNumeric($value)) {
                self::invalid($rule,'value');
            }
            if (in_array($op,['in','not_in'],true) && (!is_array($value) || !array_is_list($value))) {
                self::invalid($rule,'value','expected_list');
            }
            return $p;
        }
        if ($rule === 'custom_rule') {
            self::nonempty($rule,'handler',$p['handler'] ?? null);
            foreach (['args','sandbox_context'] as $key) {
                if (array_key_exists($key,$p) && !is_array($p[$key])) {
                    self::invalid($rule,$key);
                }
            }
            return $p;
        }

        // A UTC evaluator checks the syntax of offset-free local literals at
        // load time, without guessing the eventual business timezone.
        $e=$evaluator ?? new DateTimeEvaluator('UTC');
        if (in_array($rule,['date_equals','date_before','date_after','absolute'],true)) {
            if ($p === [] || ($rule !== 'absolute' && !isset($p['value']))) {
                self::invalid($rule,'value','missing_parameter');
            }
            foreach ($p as $key=>$value) {
                if (!is_string($value) || (!DateTimeEvaluator::isValidCalendarDate($value) && $e->toDateTime($value) === null)) {
                    self::invalid($rule,$key);
                }
            }
            return $p;
        }
        if ($rule === 'cron') {
            if (!is_string($p['expression'] ?? null) || !CronExpression::isValidExpression($p['expression'])) {
                self::inconsistent($rule,'invalid_cron_expression');
            }
            return $p;
        }
        if ($rule === 'time') {
            $op=$p['operator'] ?? null;
            $source=$p['source'] ?? null;
            if (!in_array($op,['before','after','between','older_than','younger_than'],true)) {
                self::invalid($rule,'operator');
            }
            if (!is_string($source) || (!in_array($source,['now','session_start','last_transition'],true)
                && preg_match('/^context\[[^\[\]]+\]$/D',$source)!==1)) {
                self::invalid($rule,'source');
            }
            if (str_starts_with($source,'context[') && trim(substr($source,8,-1)) === '') {
                self::invalid($rule,'source');
            }
            $target=$p['target'] ?? null;
            if (in_array($op,['older_than','younger_than'],true)) {
                if (DateTimeEvaluator::durationSeconds($target) === null) {
                    self::invalid($rule,'target');
                }
            } elseif ($op==='between') {
                if (!is_array($target) || !array_is_list($target) || count($target)!==2
                    || $e->toDateTime($target[0])===null || $e->toDateTime($target[1])===null) {
                    self::invalid($rule,'target');
                }
                // Only resolve relative ordering at runtime with the actual
                // evaluator (a local literal may be mixed with an offset).
                if ($evaluator !== null && $e->toDateTime($target[0]) > $e->toDateTime($target[1])) {
                    self::inconsistent($rule,'inverted_range');
                }
            } elseif ($e->toDateTime($target)===null) {
                self::invalid($rule,'target');
            }
            return $p;
        }

        // Calendar, recurring time, weekday and age families.
        if ($rule === 'time_window' && array_key_exists('window_id',$p)) {
            self::nonempty($rule,'window_id',$p['window_id']);
        }
        if (array_diff_key($p,['window_id'=>true])===[]) {
            self::invalid($rule,'params','missing_constraints');
        }
        foreach (['start_date','end_date'] as $key) {
            if (array_key_exists($key,$p) && (!is_string($p[$key]) || !DateTimeEvaluator::isValidCalendarDate($p[$key]))) {
                self::invalid($rule,$key);
            }
        }
        foreach (['start_time','end_time'] as $key) {
            if (array_key_exists($key,$p) && (!is_string($p[$key]) || !DateTimeEvaluator::isValidClockTime($p[$key]))) {
                self::invalid($rule,$key);
            }
        }
        if (isset($p['start_date'],$p['end_date']) && $p['start_date'] > $p['end_date']) {
            self::inconsistent($rule,$rule.'_inconsistent');
        }
        foreach (['min','max','min_session_age','max_session_age'] as $key) {
            if (array_key_exists($key,$p) && (!is_int($p[$key]) || $p[$key]<0)) {
                self::invalid($rule,$key);
            }
        }
        $min=$p['min'] ?? $p['min_session_age'] ?? null;
        $max=$p['max'] ?? $p['max_session_age'] ?? null;
        if ($min!==null && $max!==null && $min>$max) {
            self::inconsistent($rule,'session_age_inconsistent');
        }
        if (array_key_exists('weekdays',$p)) {
            $days=$p['weekdays'];
            if (!is_array($days) || !array_is_list($days) || $days===[]) {
                self::invalid($rule,'weekdays');
            }
            foreach ($days as $day) {
                if (!is_string($day) || !in_array(strtolower($day),['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],true)) {
                    self::invalid($rule,'weekdays');
                }
            }
        }
        return $p;
    }

    public static function finiteNumeric(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float)$value);
    }

    private static function nonempty(string $rule,string $field,mixed $value): void
    {
        if (!is_string($value) || trim($value)==='') {
            self::invalid($rule,$field);
        }
    }

    private static function invalid(string $rule,string $field,string $reason='invalid_parameter'): never
    {
        throw new InvalidRuleFormatException('Parámetro de regla inválido.',[
            'rule'=>$rule,'field'=>$field,'reason'=>$reason,
        ]);
    }

    private static function inconsistent(string $rule,string $reason): never
    {
        throw new TemporalValidationException($rule,'Restricción temporal incoherente.',['reason'=>$reason]);
    }
}
