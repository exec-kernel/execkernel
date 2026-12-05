<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class VersionCompatibilityException extends GraphException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-060',
            message: $message,
            context: $context,
        );
    }
}
