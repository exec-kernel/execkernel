<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class ContextValueRule implements RuleInterface
{
    public function getType(): string
    {
        return 'context_value';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function evaluate(array $params, Edge $edge, SessionState $state, ?\DateTimeImmutable $now = null): ConditionEvaluationResult
    {
        $params = RuleParameterContract::validate($this->getType(), $params);

        $key = $this->getString($params, ['key']);
        $operator = $this->getString($params, ['operator', 'op']);

        if ($key === null || $operator === null) {
            throw new InvalidRuleFormatException('Regla context_value incompleta.', [
                'rule' => $this->getType(),
            ]);
        }

        $contextValues = $state->context->all();
        $hasKey = array_key_exists($key, $contextValues);
        $current = $contextValues[$key] ?? null;

        $comparisonValue = $params['value'] ?? null;

        $allowed = self::matches($operator, $hasKey, $current, $comparisonValue);

        if (!$allowed) {
            $ekCode = $hasKey ? 'EK-RULE-003' : 'EK-SESSION-003';

            return ConditionEvaluationResult::blocked($this->getType(), 'context_value_failed', [
                'key' => $key,
                'operator' => $operator,
                'value' => $comparisonValue,
                'actual' => $current,
                'has_key' => $hasKey,
            ], $ekCode);
        }

        return ConditionEvaluationResult::allowed();
    }

    /** Pure predicate used also for finite-domain contradiction proofs. */
    public static function matches(string $operator, bool $hasKey, mixed $current, mixed $comparisonValue): bool
    {
        return match ($operator) {
            'exists' => $hasKey,
            'not_exists' => !$hasKey,
            '==' => $hasKey && $current === $comparisonValue,
            '!=' => $hasKey && $current !== $comparisonValue,
            '>' => $hasKey && RuleParameterContract::finiteNumeric($current) && RuleParameterContract::finiteNumeric($comparisonValue) && $current > $comparisonValue,
            '>=' => $hasKey && RuleParameterContract::finiteNumeric($current) && RuleParameterContract::finiteNumeric($comparisonValue) && $current >= $comparisonValue,
            '<' => $hasKey && RuleParameterContract::finiteNumeric($current) && RuleParameterContract::finiteNumeric($comparisonValue) && $current < $comparisonValue,
            '<=' => $hasKey && RuleParameterContract::finiteNumeric($current) && RuleParameterContract::finiteNumeric($comparisonValue) && $current <= $comparisonValue,
            'in' => $hasKey && is_array($comparisonValue) && in_array($current, $comparisonValue, true),
            'not_in' => $hasKey && is_array($comparisonValue) && !in_array($current, $comparisonValue, true),
            'contains' => $hasKey && self::containsValue($current, $comparisonValue),
            'not_contains' => $hasKey && !self::containsValue($current, $comparisonValue),
            default => throw new InvalidRuleFormatException('Operador context_value inválido.', [
                'rule' => 'context_value',
                'operator' => $operator,
            ]),
        };
    }

    private static function containsValue(mixed $current, mixed $comparisonValue): bool
    {
        if (is_array($current)) {
            return in_array($comparisonValue, $current, true);
        }

        if (is_string($current)) {
            if (!is_string($comparisonValue)) {
                return false;
            }

            return str_contains($current, $comparisonValue);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $params
     * @param string[] $keys
     */
    private function getString(array $params, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }

            $value = $params[$key];
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
