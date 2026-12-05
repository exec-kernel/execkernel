<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

interface ExceptionFactoryInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function fromArray(array $data): ExecKernelException;

    /**
     * @param array<string, mixed> $context
     */
    public function fromCode(string $code, array $context = []): ExecKernelException;
}
