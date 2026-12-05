<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class TimeConditionRule implements RuleInterface
{
    private const ALLOWED_OPERATORS = [
        'before',
        'after',
        'between',
        'older_than',
        'younger_than',
    ];

    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'time';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        $params = RuleParameterContract::validate($this->getType(), $params, $this->dateTimeEvaluator);

        if ($now === null) {
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para time.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $operator = $this->parseOperator($params, $edge->id);
        $source = $this->parseSource($params, $edge->id);
        $target = $this->parseTarget($params, $operator, $edge->id);

        $sourceDate = $this->dateTimeEvaluator->resolveSource($source, $state, $now);
        if ($sourceDate === null) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'time_source_unresolved',
                [
                    'source' => $source,
                    'edge' => $edge->id,
                ],
                'EK-TIME-001',
            );
        }

        $allowed = $this->dateTimeEvaluator->evaluateTimeOperator($operator, $sourceDate, $target, $now);
        if ($allowed === null) {
            throw new InvalidRuleFormatException('Regla time con target inválido.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
                'operator' => $operator,
                'target' => $target,
            ]);
        }

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'time_rule_blocked',
                [
                    'operator' => $operator,
                    'source' => $source,
                    'target' => $target,
                    'resolved_source' => $sourceDate->getTimestamp(),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseOperator(array $params, int $edgeId): string
    {
        $operator = $params['operator'] ?? null;
        if (!is_string($operator) || !in_array($operator, self::ALLOWED_OPERATORS, true)) {
            throw new InvalidRuleFormatException('Operador time inválido.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'operator' => $operator,
            ]);
        }

        return $operator;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseSource(array $params, int $edgeId): string
    {
        $source = $params['source'] ?? null;
        if (!is_string($source) || $source === '') {
            throw new InvalidRuleFormatException('Source inválido en regla time.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        if ($source === 'now' || $source === 'session_start' || $source === 'last_transition') {
            return $source;
        }

        if (preg_match('/^context\\[[^\\]]+\\]$/', $source) === 1) {
            return $source;
        }

        throw new InvalidRuleFormatException('Source inválido en regla time.', [
            'rule' => $this->getType(),
            'edge' => $edgeId,
            'source' => $source,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseTarget(array $params, string $operator, int $edgeId): mixed
    {
        if (!array_key_exists('target', $params)) {
            throw new InvalidRuleFormatException('Target ausente en regla time.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'operator' => $operator,
            ]);
        }

        $target = $params['target'];
        $valid = match ($operator) {
            'before', 'after' => is_string($target) || is_int($target) || $target instanceof DateTimeImmutable,
            'between' => is_array($target),
            'older_than', 'younger_than' => is_int($target) || (is_string($target) && $target !== '' && ctype_digit($target)),
            default => false,
        };

        if (!$valid) {
            throw new InvalidRuleFormatException('Target inválido en regla time.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'operator' => $operator,
            ]);
        }

        return $target;
    }
}
