<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class MalformedRequestException extends ApiException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message = 'Request inválida.', array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-API-001',
            message: $message,
            context: $context,
        );
    }
}
