<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SandboxDriverUnavailableException extends SandboxException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-FATAL-003',
            message: 'Sandbox no disponible.',
            context: $context,
        );
    }
}
