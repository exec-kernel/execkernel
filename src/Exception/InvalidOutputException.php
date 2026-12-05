<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class InvalidOutputException extends OutputException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-OUTPUT-002',
            message: $message,
            context: $context,
        );
    }
}
