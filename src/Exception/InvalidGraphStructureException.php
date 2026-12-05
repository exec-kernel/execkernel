<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidGraphStructureException extends SecurityException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-SEC-LOD-001',
            message: $message,
            context: $context,
        );
    }
}
