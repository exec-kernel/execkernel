<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class DateEqualsRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'date_equals';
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

        $now = $this->resolveNow($now, $edge->id);
        $target = $this->parseTargetDate($params, $edge->id);
        $comparison = $this->dateTimeEvaluator->compareDateTarget($now, $target);

        if ($comparison !== 0) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'date_equals_mismatch',
                [
                    'expected' => $target,
                    'actual' => $now->format(DateTimeImmutable::ATOM),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    private function resolveNow(?DateTimeImmutable $now, int $edgeId): DateTimeImmutable
    {
        if ($now === null) {
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para date_equals.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        return $now;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseTargetDate(array $params, int $edgeId): string
    {
        $value = $params['value'] ?? $params['date'] ?? $params['datetime'] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidRuleFormatException('Fecha objetivo ausente en date_equals.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        if (!DateTimeEvaluator::isValidCalendarDate($value) && $this->dateTimeEvaluator->toDateTime($value) === null) {
            throw new InvalidRuleFormatException('Fecha objetivo inválida en date_equals.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        return $value;
    }
}
