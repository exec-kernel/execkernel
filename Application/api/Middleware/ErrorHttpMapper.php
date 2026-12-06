<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Exception\ExecKernelException;

final class ErrorHttpMapper
{
    /** @var array<string, int> */
    private const MAP = [
        'EK-INPUT-400' => 400,
        'EK-API-001' => 400,
        'EK-API-003' => 401,
        'EK-API-004' => 404,
        'EK-SESSION-001' => 404,
        'EK-TIME-002' => 410,
        'EK-SELECT-001' => 400,
        'EK-SELECT-002' => 404,
        'EK-SELECT-003' => 400,
        'EK-SEC-NAV-001' => 400,
        'EK-SEC-NAV-002' => 403,
        'EK-SEC-CTX-001' => 400,
        'EK-META-003' => 400,
        'EK-PERF-003' => 400,
        'EK-PERF-004' => 409,
        'EK-CYCLE-001' => 409,
        'EK-CYCLE-002' => 409,
        'EK-CYCLE-003' => 409,
        'EK-SEC-CYC-001' => 409,
        'EK-RULE-003' => 403,
        'EK-SEC-CON-001' => 403,
        'EK-SEC-POL-001' => 403,
        'EK-SEC-POL-002' => 403,
        'EK-SEC-POL-003' => 429,
        'EK-SEC-POL-004' => 403,
        'EK-STATE-004' => 409,
        'EK-STATE-007' => 409,
        'EK-SEC-SES-001' => 409,
        'EK-RACE-001' => 409,
        'EK-LOCK-001' => 409,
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
