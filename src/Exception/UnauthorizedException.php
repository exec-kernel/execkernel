<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UnauthorizedException extends ApiException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message = 'No autorizado.', array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-API-003',
            message: $message,
            context: $context,
            httpStatus: 401,
        );
    }
}
