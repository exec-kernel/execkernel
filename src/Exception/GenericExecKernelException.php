<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class GenericExecKernelException extends ExecKernelException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $ekCode,
        string $message,
        array $context = [],
        ?string $severity = null,
        ?string $hint = null,
        int $httpStatus = 400,
    ) {
        parent::__construct(
            ekCode: $ekCode,
            message: $message,
            context: $context,
            severity: $severity,
            hint: $hint,
            httpStatus: $httpStatus,
        );
    }
}
