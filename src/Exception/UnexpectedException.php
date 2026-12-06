<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UnexpectedException extends SystemException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message = 'Unexpected error.', array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-SYS-001',
            message: $message,
            context: $context,
        );
    }
}
