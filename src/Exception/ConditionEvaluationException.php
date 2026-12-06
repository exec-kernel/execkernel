<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ConditionEvaluationException extends ConditionException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $ruleType, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-RULE-003',
            message: 'Condition evaluation failed.',
            context: ['rule_type' => $ruleType, ...$context],
        );
    }
}
