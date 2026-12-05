<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class CronRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'cron';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para regla cron.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $expression = $params['expression'] ?? null;
        if (!is_string($expression) || trim($expression) === '') {
            throw new InvalidRuleFormatException('Expresión cron obligatoria.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        if (!CronExpression::isValidExpression($expression)) {
            throw new InvalidRuleFormatException('Expresión cron inválida.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
                'expression' => $expression,
            ]);
        }

        $cron = CronExpression::factory($expression);
        // Cron here is a predicate over the observed local calendar minute,
        // not a calculation of the next real scheduled instant. Evaluate its
        // civil fields in UTC to avoid DST normalization by the cron library.
        $local = $this->dateTimeEvaluator->toDateTime($now);
        $civilMinute = new DateTimeImmutable($local->format('Y-m-d H:i:00'), new DateTimeZone('UTC'));
        if (!$cron->isDue($civilMinute, 'UTC')) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'cron_not_due',
                [
                    'expression' => $expression,
                    'timestamp' => $now->getTimestamp(),
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }
}
