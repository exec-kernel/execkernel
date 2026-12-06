<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class BrokenConditionReferenceException extends ConditionException
{
    public function __construct(int $conditionId, int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-RULE-004',
            message: 'Condition references a nonexistent edge.',
            context: ['condition_id' => $conditionId, 'edge_id' => $edgeId],
        );
    }
}
