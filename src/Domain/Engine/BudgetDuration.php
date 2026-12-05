<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** Reject a faulty measurement instead of silently disabling a configured budget. */
final class BudgetDuration
{
    public static function elapsed(StopwatchRunningInterface $timer):float
    {
        $duration=$timer->elapsedMs();
        if (!is_finite($duration)||$duration<0) {
            throw new \UnexpectedValueException('Invalid elapsed budget measurement.');
        }
        return $duration;
    }
}
