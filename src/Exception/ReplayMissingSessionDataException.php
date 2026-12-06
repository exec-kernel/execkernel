<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ReplayMissingSessionDataException extends ReplayException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $reason, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-REPLAY-001',
            message: 'Incomplete or inconsistent session data for replay.',
            context: ['reason' => $reason] + $context,
            severity: 'BLOCKER',
        );
    }
}
