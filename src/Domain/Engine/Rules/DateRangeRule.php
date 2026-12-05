<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class DateRangeRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'date_range';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para date_range.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $startDate = $this->parseDateValue($params['start_date'] ?? null, 'start_date', $edge->id);
        $endDate = $this->parseDateValue($params['end_date'] ?? null, 'end_date', $edge->id);

        if ($startDate === null && $endDate === null) {
            throw new InvalidRuleFormatException('Regla date_range sin límites definidos.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $allowed = $this->dateTimeEvaluator->isDateInRange($startDate, $endDate, $now);

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'date_range_blocked',
                [
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'actual' => $now->format(DateTimeImmutable::ATOM),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    private function parseDateValue(mixed $value, string $key, int $edgeId): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidRuleFormatException('Fecha inválida en date_range.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'key' => $key,
            ]);
        }

        if (!DateTimeEvaluator::isValidCalendarDate($value)) {
            throw new InvalidRuleFormatException('Fecha inválida en date_range.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'key' => $key,
            ]);
        }

        return $value;
    }
}
