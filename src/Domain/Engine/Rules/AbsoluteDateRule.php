<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use DateTimeImmutable;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;

final class AbsoluteDateRule implements RuleInterface
{
    private DateAfterRule $afterRule;
    private DateBeforeRule $beforeRule;
    private DateEqualsRule $equalsRule;

    public function __construct(private readonly DateTimeEvaluator $dateTimeEvaluator)
    {
        $this->afterRule = new DateAfterRule($dateTimeEvaluator);
        $this->beforeRule = new DateBeforeRule($dateTimeEvaluator);
        $this->equalsRule = new DateEqualsRule($dateTimeEvaluator);
    }

    public function getType(): string
    {
        return 'absolute';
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
            throw new InvalidRuleFormatException('Timestamp de evaluación ausente para absolute.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $after = $params['after'] ?? null;
        $before = $params['before'] ?? null;
        $equals = $params['equals'] ?? null;

        if ($after === null && $before === null && $equals === null) {
            throw new InvalidRuleFormatException('Regla absolute sin valores definidos.', [
                'rule' => $this->getType(),
                'edge' => $edge->id,
            ]);
        }

        $checks = [];
        if ($after !== null) {
            $checks[] = ['type' => 'after', 'rule' => $this->afterRule, 'value' => $after];
        }

        if ($before !== null) {
            $checks[] = ['type' => 'before', 'rule' => $this->beforeRule, 'value' => $before];
        }

        if ($equals !== null) {
            $checks[] = ['type' => 'equals', 'rule' => $this->equalsRule, 'value' => $equals];
        }

        foreach ($checks as $check) {
            if (!is_string($check['value']) || $check['value'] === '') {
                throw new InvalidRuleFormatException('Fecha inválida en absolute.', [
                    'rule' => $this->getType(),
                    'edge' => $edge->id,
                    'constraint' => $check['type'],
                ]);
            }

            $result = $check['rule']->evaluate(
                ['value' => $check['value']],
                $edge,
                $state,
                $now,
            );

            if (!$result->allowed) {
                return ConditionEvaluationResult::blocked(
                    $this->getType(),
                    sprintf('absolute_not_%s', $check['type']),
                    [
                        'constraint' => $check['type'],
                        'context' => $result->context,
                    ],
                    'EK-TIME-001',
                );
            }
        }

        return ConditionEvaluationResult::allowed();
    }
}
