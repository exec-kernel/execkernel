<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class SessionAgeRule implements RuleInterface
{
    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
    }

    public function getType(): string
    {
        return 'session_age';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para session_age.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        [$minAge, $maxAge] = $this->extractBounds($params, $edge->id);

        $allowed = $this->dateTimeEvaluator->isSessionAgeAllowed(
            $state->createdAt,
            $minAge,
            $maxAge,
            $now,
        );

        if (!$allowed) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'session_age_out_of_range',
                [
                    'min' => $minAge,
                    'max' => $maxAge,
                    'created_at' => $state->createdAt,
                ],
                'EK-TIME-001',
            );
        }

        return ConditionEvaluationResult::allowed();
    }

    private function extractBounds(array $params, int $edgeId): array
    {
        $min = $params['min'] ?? $params['min_session_age'] ?? null;
        $max = $params['max'] ?? $params['max_session_age'] ?? null;

        if ($min === null && $max === null) {
            throw new InvalidRuleFormatException('Regla session_age sin valores de rango.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        if (!is_null($min) && !is_int($min)) {
            throw new InvalidRuleFormatException('Valor mínimo session_age inválido.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        if (!is_null($max) && !is_int($max)) {
            throw new InvalidRuleFormatException('Valor máximo session_age inválido.', [
                'rule' => $this->getType(),
                'edge' => $edgeId,
            ]);
        }

        return [$min, $max];
    }
}
