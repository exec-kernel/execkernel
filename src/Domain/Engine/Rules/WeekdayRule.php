<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class WeekdayRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'weekday';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para weekday.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $weekdays = $params['weekdays'] ?? null;

        if (!is_array($weekdays) || $weekdays === []) {
            throw new InvalidRuleFormatException('Lista de weekdays obligatoria.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        foreach ($weekdays as $weekday) {
            if (!is_string($weekday) || $weekday === '') {
                throw new InvalidRuleFormatException('Lista de weekdays inválida.', [
                    'rule' => $this->getType(),
                    'edge' => $edge->id,
                ]);
            }
        }

        $allowed = $this->dateTimeEvaluator->isWeekdayAllowed($weekdays, $now);

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'weekday_blocked',
                [
                    'weekdays' => $weekdays,
                    'actual' => strtolower($now->format('l')),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }
}
