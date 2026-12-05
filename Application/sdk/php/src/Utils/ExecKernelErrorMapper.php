<?php

declare(strict_types=1);

namespace ExecKernel\Utils;

use ExecKernel\DTO\ErrorDTO;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\Exceptions\ExecKernelRemoteErrorException;

final class ExecKernelErrorMapper
{
    public function fromThrowable(\Throwable $throwable): ExecKernelException
    {
        if ($throwable instanceof ExecKernelException) {
            return $throwable;
        }

        if ($throwable instanceof \ExecKernel\Exception\ExecKernelException) {
            return $this->fromErrorDto(new ErrorDTO($throwable->ekCode,$throwable->getMessage(),
                $throwable->severity,$throwable->context,$throwable->hint));
        }

        return new ExecKernelRemoteErrorException('EK-SYS-001','Unexpected SDK adapter error',previous:$throwable);
    }

    public function fromErrorDto(ErrorDTO $error): ExecKernelException
    {
        $category = $this->categoryFromCode($error->ekCode);
        $details = array_replace($error->details, $error->context);
        if ($error->hint !== null && !array_key_exists('hint', $details)) {
            $details['hint'] = $error->hint;
        }

        return match ($category) {
            'SESSION', 'STATE', 'CYCLE', 'SELECT' => new ExecKernelInvalidStateException(
                $error->ekCode,
                $error->message,
                $details,
                $error->severity,
                $error->hint,
            ),
            default => new ExecKernelRemoteErrorException(
                $error->ekCode,
                $error->message,
                $details,
                $error->severity,
                $error->hint,
            ),
        };
    }

    private function categoryFromCode(string $code): string
    {
        $parts = explode('-', $code);
        return $parts[1] ?? 'UNKNOWN';
    }
}
