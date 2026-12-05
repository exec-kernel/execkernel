<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidMetadataException extends MetadataException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-VALID-001',
            message: $message,
            context: $context,
        );
    }
}
