<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Exception\ExecKernelException;

final class ErrorHttpMapper
{
    /** @var array<string, int> */
    private const MAP = [
        'EK-INPUT-400' => 400,
        'EK-FLOW-404' => 404,
        'EK-NODE-404' => 404,
        'EK-EDGE-404' => 400,
        'EK-CYCLE-001' => 409,
        'EK-RULE-403' => 403,
        'EK-VERSION-100' => 400,
        'EK-ENGINE-500' => 500,
    ];

    public function resolveStatus(\Throwable $exception): int
    {
        if ($exception instanceof ExecKernelException) {
            $ekCode = strtoupper($exception->ekCode);
            if (array_key_exists($ekCode, self::MAP)) {
                return self::MAP[$ekCode];
            }

            if (str_starts_with($ekCode,'EK-SYS-')||str_starts_with($ekCode,'EK-INT-')) return 500;
            $status=$exception->httpStatus();
            return $status>=400&&$status<=599?$status:500;
        }

        return self::MAP['EK-ENGINE-500'];
    }
}
