<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ReplayNonDeterministicRuleException extends ReplayException
{
    public function __construct(string $ruleType)
    {
        parent::__construct(
            ekCode: 'EK-REPLAY-003',
            message: 'Regla no determinista detectada durante replay.',
            context: ['rule_type' => $ruleType],
            severity: 'RULE_FAILURE',
        );
    }
}
