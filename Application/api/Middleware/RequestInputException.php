<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class RequestInputException extends ExecKernelException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-INPUT-400',
            message: $message,
            context: $context,
            httpStatus: 400,
        );
    }
}
