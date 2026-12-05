<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class TimeRangeRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'time_range';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para time_range.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $startTime = $this->parseTimeValue($params['start_time'] ?? null, 'start_time', $edge->id);
        $endTime = $this->parseTimeValue($params['end_time'] ?? null, 'end_time', $edge->id);

        if ($startTime === null && $endTime === null) {
            throw new InvalidRuleFormatException('Regla time_range sin límites definidos.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $allowed = $this->dateTimeEvaluator->isTimeInRange($startTime, $endTime, $now);

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'time_range_blocked',
                [
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'actual' => $now->format('H:i'),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    private function parseTimeValue(mixed $value, string $key, int $edgeId): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidRuleFormatException('Hora inválida en time_range.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'key' => $key,
            ]);
        }

        if (!DateTimeEvaluator::isValidClockTime($value)) {
            throw new InvalidRuleFormatException('Hora inválida en time_range.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'key' => $key,
            ]);
        }

        return $value;
    }
}
