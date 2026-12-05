<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class TimeWindowRule implements RuleInterface
{
    private const ALLOWED_WEEKDAYS = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
    ];

    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'time_window';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para regla temporal.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        if (!$this->hasAnyConstraint($params)) {
            throw new InvalidRuleFormatException('Regla time_window sin restricciones definidas.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $startDate = $this->parseDateValue($params, 'start_date', $edge->id);
        $endDate = $this->parseDateValue($params, 'end_date', $edge->id);
        $startTime = $this->parseTimeValue($params, 'start_time', $edge->id);
        $endTime = $this->parseTimeValue($params, 'end_time', $edge->id);
        $weekdays = $this->parseWeekdays($params, $edge->id);

        $validatedParams = $params;
        if ($startDate !== null) {
            $validatedParams['start_date'] = $startDate;
        }
        if ($endDate !== null) {
            $validatedParams['end_date'] = $endDate;
        }
        if ($startTime !== null) {
            $validatedParams['start_time'] = $startTime;
        }
        if ($endTime !== null) {
            $validatedParams['end_time'] = $endTime;
        }
        if ($weekdays !== null) {
            $validatedParams['weekdays'] = $weekdays;
        }

        $allowed = $this->dateTimeEvaluator->validateTimeWindow($validatedParams, $state->createdAt, $now);

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'time_window_blocked',
                [
                    'params' => $validatedParams,
                    'created_at' => $state->createdAt,
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function hasAnyConstraint(array $params): bool
    {
        $keys = [
            'start_date',
            'end_date',
            'start_time',
            'end_time',
            'weekdays',
            'min_session_age',
            'max_session_age',
        ];

        foreach ($keys as $key) {
            if (array_key_exists($key, $params)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseDateValue(array $params, string $key, int $edgeId): ?string
    {
        if (!array_key_exists($key, $params)) {
            return null;
        }

        $value = $params[$key];
        if (!is_string($value) || $value === '') {
            throw new InvalidRuleFormatException('Fecha inválida en time_window.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'field' => $key,
            ]);
        }

        if (!DateTimeEvaluator::isValidCalendarDate($value)) {
            throw new InvalidRuleFormatException('Fecha inválida en time_window.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'field' => $key,
            ]);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function parseTimeValue(array $params, string $key, int $edgeId): ?string
    {
        if (!array_key_exists($key, $params)) {
            return null;
        }

        $value = $params[$key];
        if (!is_string($value) || $value === '') {
            throw new InvalidRuleFormatException('Hora inválida en time_window.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'field' => $key,
            ]);
        }

        if (!DateTimeEvaluator::isValidClockTime($value)) {
            throw new InvalidRuleFormatException('Hora inválida en time_window.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'field' => $key,
            ]);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $params
     * @return string[]|null
     */
    private function parseWeekdays(array $params, int $edgeId): ?array
    {
        if (!array_key_exists('weekdays', $params)) {
            return null;
        }

        $weekdays = $params['weekdays'];
        if (!is_array($weekdays) || $weekdays === []) {
            throw new InvalidRuleFormatException('Lista de weekdays inválida en time_window.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
                'field' => 'weekdays',
            ]);
        }

        $normalized = [];
        foreach ($weekdays as $weekday) {
            if (!is_string($weekday) || $weekday === '') {
                throw new InvalidRuleFormatException('Lista de weekdays inválida en time_window.', [
                    'rule' => $this->getType(),
                    'edge' => $edgeId,
                    'field' => 'weekdays',
                ]);
            }

            $normalizedDay = strtolower($weekday);
            if (!in_array($normalizedDay, self::ALLOWED_WEEKDAYS, true)) {
                throw new InvalidRuleFormatException('Lista de weekdays inválida en time_window.', [
                    'rule' => $this->getType(),
                    'edge' => $edgeId,
                    'field' => 'weekdays',
                ]);
            }

            $normalized[] = $normalizedDay;
        }

        return $normalized;
    }
}
