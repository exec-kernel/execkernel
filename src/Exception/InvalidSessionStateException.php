<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class InvalidSessionStateException extends SessionException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-SESSION-002',
            message: 'Session state is corrupted.',
            context: $context,
            severity: 'FATAL',
        );
    }
}
