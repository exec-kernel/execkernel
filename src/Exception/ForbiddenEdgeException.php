<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ForbiddenEdgeException extends SecurityException
{
    public readonly ?string $rule;
    public readonly ?string $reason;
    public readonly ?string $blockedEkCode;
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
        ?string $blockedEkCode = null,
        array $details = [],
    ) {
        $this->rule = $rule;
        $this->reason = $reason;
        $this->blockedEkCode = $blockedEkCode;
        $this->details = $details !== [] ? $details : null;

        $context = [
            'edge_id' => $edgeId,
        ];

        if ($rule !== null) {
            $context['rule'] = $rule;
        }
        if ($reason !== null) {
            $context['reason'] = $reason;
        }
        if ($blockedEkCode !== null) {
            $context['blocked_ek_code'] = $blockedEkCode;
        }
        if ($details !== []) {
            $context['details'] = $details;
        }

        parent::__construct(
            ekCode: 'EK-SEC-NAV-002',
            message: 'Edge bloqueado por condiciones de seguridad.',
            context: $context,
        );
    }
}
