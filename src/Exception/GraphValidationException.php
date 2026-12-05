<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class GraphValidationException extends GraphException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [], string $ekCode = 'EK-VALID-001')
    {
        parent::__construct(
            ekCode: $ekCode,
            message: $message,
            context: $context,
        );
    }
}
