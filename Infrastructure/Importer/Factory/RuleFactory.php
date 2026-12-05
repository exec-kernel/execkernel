<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Exception\ImporterMalformedSchemaException;
use ExecKernel\Exception\ImporterUnsupportedRuleException;

final class RuleFactory
{
    /**
     * @param array<string, mixed> $rule
     */
    public function create(array $rule): Condition
    {
        $type = $rule['type'] ?? $rule['rule'] ?? null;
        if (!is_string($type) || $type === '') {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        $normalized = $this->normalizeRuleType($type, $rule);
        $version = $this->extractVersion($rule);

        return new Condition(
            rule: $normalized['rule'],
            params: $normalized['params'],
            version: $version,
        );
    }

    /**
     * @param array<string, mixed> $rule
     * @return array{rule: string, params: array<string, mixed>}
     */
    private function normalizeRuleType(string $type, array $rule): array
    {
        return match ($type) {
            'contextEquals', 'context_equals' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '=='),
            ],
            'contextNotEquals', 'context_not_equals' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '!='),
            ],
            'contextGreaterThan', 'context_greater_than' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '>'),
            ],
            'contextGreaterOrEqual', 'context_greater_or_equal', 'contextGreaterThanOrEqual', 'context_greater_than_or_equal' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '>='),
            ],
            'contextLessThan', 'context_less_than' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '<'),
            ],
            'contextLessOrEqual', 'context_less_or_equal', 'contextLessThanOrEqual', 'context_less_than_or_equal' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, '<='),
            ],
            'contextIn', 'context_in' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'in'),
            ],
            'contextNotIn', 'context_not_in' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'not_in'),
            ],
            'contextContains', 'context_contains' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'contains'),
            ],
            'contextNotContains', 'context_not_contains' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'not_contains'),
            ],
            'contextExists', 'context_exists' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'exists'),
            ],
            'contextNotExists', 'context_not_exists' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, 'not_exists'),
            ],
            'contextValue', 'context_value' => [
                'rule' => 'context_value',
                'params' => $this->contextParams($rule, null),
            ],
            'visitedNode', 'visited_node' => [
                'rule' => 'visited_node',
                'params' => $this->simpleIntParam($rule, 'nodeId', 'node'),
            ],
            'selectedEdge', 'selected_edge' => [
                'rule' => 'selected_edge',
                'params' => $this->simpleIntParam($rule, 'edgeId', 'edge'),
            ],
            'time', 'timeCondition', 'time_condition' => [
                'rule' => 'time',
                'params' => $this->timeConditionParams($rule),
            ],
            'timeWindow', 'time_window' => [
                'rule' => 'time_window',
                'params' => $this->compositeTimeWindowParams($rule),
            ],
            'dateRange', 'date_range' => [
                'rule' => 'date_range',
                'params' => $this->dateRangeParams($rule),
            ],
            'timeRange', 'time_range' => [
                'rule' => 'time_range',
                'params' => $this->timeRangeParams($rule),
            ],
            'weekday', 'weekday_rule', 'weekday_rules' => [
                'rule' => 'weekday',
                'params' => $this->weekdayParams($rule),
            ],
            'sessionAge', 'session_age' => [
                'rule' => 'session_age',
                'params' => $this->sessionAgeParams($rule),
            ],
            'absolute', 'absolute_datetime', 'absolute_datetime_rule' => [
                'rule' => 'absolute',
                'params' => $this->absoluteTimeParams($rule),
            ],
            'cron', 'cron_expression' => [
                'rule' => 'cron',
                'params' => $this->cronParams($rule),
            ],
            'authz', 'authz_policy', 'authzPolicy', 'authzPolicies' => [
                'rule' => 'authz_policy',
                'params' => $this->authzParams($rule),
            ],
            'custom', 'custom_rule' => [
                'rule' => 'custom_rule',
                'params' => $this->customParams($rule),
            ],
            default => throw new ImporterUnsupportedRuleException([
                'rule_type' => $type,
                'rule' => $rule,
            ]),
        };
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function extractVersion(array $rule): ?string
    {
        $version = $rule['version'] ?? $rule['rule.version'] ?? null;
        if ($version === null) {
            return null;
        }

        if (!is_string($version) || trim($version) === '') {
            throw new ImporterMalformedSchemaException([
                'version' => $version,
                'rule' => $rule,
            ]);
        }

        if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version) !== 1) {
            throw new ImporterMalformedSchemaException([
                'version' => $version,
                'rule' => $rule,
            ]);
        }

        return $version;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function contextParams(array $rule, ?string $defaultOperator): array
    {
        $key = $this->readAlias($rule, ['key','field']);
        $operator = $this->readAlias($rule, ['operator','op']) ?? $defaultOperator;
        $value = $rule['value'] ?? null;
        if (($defaultOperator !== null && $operator !== $defaultOperator)
            || (!in_array($operator, ['exists','not_exists'], true) && !array_key_exists('value', $rule))) {
            throw new ImporterMalformedSchemaException(['reason'=>'invalid_context_operand', 'rule'=>$rule]);
        }

        if (!is_string($key) || $key === '' || !is_string($operator) || $operator === '') {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return [
            'key' => $key,
            'operator' => $operator,
            'value' => $value,
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function simpleIntParam(array $rule, string $primaryKey, string $aliasKey): array
    {
        $isNode = $primaryKey === 'nodeId';
        $value = $this->readAlias($rule, [$primaryKey, $aliasKey, $isNode ? 'node_id' : 'edge_id']);
        if (!is_int($value)) {
            throw new ImporterMalformedSchemaException(['rule'=>$rule]);
        }
        $params=[$primaryKey=>$value];
        $flag=$isNode ? 'must_be_visited' : 'must_be_used';
        $names=[$flag,$isNode?'mustBeVisited':'mustBeUsed','expected'];
        foreach ($names as $name) {
            if (array_key_exists($name,$rule)) {
                $expected=$this->readAlias($rule,$names);
                if (!is_bool($expected)) {
                    throw new ImporterMalformedSchemaException(['reason'=>'invalid_history_flag','rule'=>$rule]);
                }
                $params[$flag]=$expected;
                break;
            }
        }
        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function timeConditionParams(array $rule): array
    {
        $operator = $this->readAlias($rule, ['operator','op']);
        $source = $rule['source'] ?? null;
        $target = $rule['target'] ?? null;

        if ($operator === 'between' && $target === null) {
            $from = $rule['from'] ?? null;
            $to = $rule['to'] ?? null;
            if (is_string($from) && is_string($to)) {
                $target = [$from, $to];
            }
        }

        if (!is_string($operator) || $operator === '' || !is_string($source) || $source === '' || $target === null) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return [
            'operator' => $operator,
            'source' => $source,
            'target' => $target,
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function compositeTimeWindowParams(array $rule): array
    {
        $params = [];
        $params = $this->appendStringParam($params, $rule, 'start_date', ['start_date', 'startDate', 'from']);
        $params = $this->appendStringParam($params, $rule, 'end_date', ['end_date', 'endDate', 'to']);
        $params = $this->appendStringParam($params, $rule, 'start_time', ['start_time', 'startTime']);
        $params = $this->appendStringParam($params, $rule, 'end_time', ['end_time', 'endTime']);
        $params = $this->appendArrayParam($params, $rule, 'weekdays', ['weekdays']);
        $params = $this->appendIntParam($params, $rule, 'min_session_age', ['min_session_age', 'minSessionAge', 'min']);
        $params = $this->appendIntParam($params, $rule, 'max_session_age', ['max_session_age', 'maxSessionAge', 'max']);
        $params = $this->appendStringParam($params, $rule, 'window_id', ['window_id']);

        if ($params === []) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function dateRangeParams(array $rule): array
    {
        $params=$this->appendStringParam([], $rule, 'start_date', ['start_date','startDate']);
        $params=$this->appendStringParam($params, $rule, 'end_date', ['end_date','endDate']);
        if ($params===[]) {
            throw new ImporterMalformedSchemaException(['rule'=>$rule]);
        }
        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function timeRangeParams(array $rule): array
    {
        $params=$this->appendStringParam([], $rule, 'start_time', ['start_time','startTime']);
        $params=$this->appendStringParam($params, $rule, 'end_time', ['end_time','endTime']);
        if ($params===[]) {
            throw new ImporterMalformedSchemaException(['rule'=>$rule]);
        }
        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function weekdayParams(array $rule): array
    {
        $weekdays = $rule['weekdays'] ?? null;
        if (!is_array($weekdays) || $weekdays === []) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        foreach ($weekdays as $weekday) {
            if (!is_string($weekday) || $weekday === '') {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
        }

        return [
            'weekdays' => $weekdays,
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function sessionAgeParams(array $rule): array
    {
        $params = [];
        $params = $this->appendIntParam($params, $rule, 'min', ['min', 'min_session_age', 'minSessionAge']);
        $params = $this->appendIntParam($params, $rule, 'max', ['max', 'max_session_age', 'maxSessionAge']);

        if ($params === []) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function absoluteTimeParams(array $rule): array
    {
        $params = [];
        $params = $this->appendStringParam($params, $rule, 'after', ['after', 'start_date', 'startDate']);
        $params = $this->appendStringParam($params, $rule, 'before', ['before', 'end_date', 'endDate']);
        $params = $this->appendStringParam($params, $rule, 'equals', ['equals']);

        if ($params === []) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function cronParams(array $rule): array
    {
        $expression = $this->readAlias($rule, ['expression','cron']);
        if (!is_string($expression) || $expression === '') {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        return [
            'expression' => $expression,
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function authzParams(array $rule): array
    {
        $policy = $rule['policy'] ?? $rule['policy_id'] ?? $rule['policyId'] ?? $rule['id'] ?? null;
        $policies = $rule['policies'] ?? null;

        if ($policy === null && $policies === null) {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        $params = [];
        if ($policy !== null) {
            if (!is_string($policy) && !is_array($policy)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params['policy'] = $policy;
        }
        if ($policies !== null) {
            if (!is_array($policies)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params['policies'] = $policies;
        }

        $params = $this->appendArrayParam($params, $rule, 'roles', ['roles']);
        $params = $this->appendArrayParam($params, $rule, 'actions', ['actions']);
        $params = $this->appendStringParam($params, $rule, 'resource', ['resource']);
        $params = $this->appendStringParam($params, $rule, 'effect', ['effect']);
        if (array_key_exists('conditions', $rule)) {
            $conditions = $rule['conditions'];
            if (!is_array($conditions)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params['conditions'] = $conditions;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $rule
     * @param string $targetKey
     * @param string[] $sourceKeys
     * @return array<string, mixed>
     */
    private function appendStringParam(array $params, array $rule, string $targetKey, array $sourceKeys): array
    {
        foreach ($sourceKeys as $key) {
            if (!array_key_exists($key, $rule)) {
                continue;
            }
            $value = $this->readAlias($rule, $sourceKeys);
            if (!is_string($value) || $value === '') {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params[$targetKey] = $value;
            break;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $rule
     * @param string $targetKey
     * @param string[] $sourceKeys
     * @return array<string, mixed>
     */
    private function appendIntParam(array $params, array $rule, string $targetKey, array $sourceKeys): array
    {
        foreach ($sourceKeys as $key) {
            if (!array_key_exists($key, $rule)) {
                continue;
            }
            $value = $this->readAlias($rule, $sourceKeys);
            if (!is_int($value)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params[$targetKey] = $value;
            break;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $rule
     * @param string $targetKey
     * @param string[] $sourceKeys
     * @return array<string, mixed>
     */
    private function appendArrayParam(array $params, array $rule, string $targetKey, array $sourceKeys): array
    {
        foreach ($sourceKeys as $key) {
            if (!array_key_exists($key, $rule)) {
                continue;
            }
            $value = $this->readAlias($rule, $sourceKeys);
            if (!is_array($value)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $params[$targetKey] = $value;
            break;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function customParams(array $rule): array
    {
        $handler = $rule['handler'] ?? null;
        if (!is_string($handler) || $handler === '') {
            throw new ImporterMalformedSchemaException([
                'rule' => $rule,
            ]);
        }

        $params=['handler'=>$handler];
        foreach (['args','sandbox_context'] as $key) {
            $params=$this->appendArrayParam($params,$rule,$key,[$key]);
        }
        return $params;
    }
    private function readAlias(array $rule,array $keys): mixed
    {
        $found=false;
        $value=null;
        foreach ($keys as $key) {
            if (!array_key_exists($key,$rule)) {
                continue;
            }
            if ($found && $rule[$key] !== $value) {
                throw new ImporterMalformedSchemaException(['reason'=>'conflicting_rule_aliases','field'=>$key]);
            }
            $value=$rule[$key];
            $found=true;
        }
        return $value;
    }
}
