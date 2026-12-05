<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EdgeConditionBlockedException extends EdgeException
{
    public readonly ?string $rule;
    public readonly ?string $reason;
    /**
     * @var array<string, mixed>|null
     */
    public readonly ?array $details;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        int $edgeId,
        ?string $rule = null,
        ?string $reason = null,
        ?string $ekCode = null,
        array $details = [],
    )
    {
        $this->rule = $rule;
        $this->reason = $reason;
        $this->details = $details !== [] ? $details : null;

        $context = ['edge_id' => $edgeId];
        if ($rule !== null) {
            $context['rule'] = $rule;
        }
        if ($reason !== null) {
            $context['reason'] = $reason;
        }
        if ($details !== []) {
            $context['details'] = $details;
        }

        parent::__construct(
            ekCode: $ekCode ?? 'EK-RULE-003',
            message: 'Condiciones del edge no satisfechas.',
            context: $context,
        );
    }
}
