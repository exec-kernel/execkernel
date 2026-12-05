<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** Elapsed wall time, independent of the session/calendar clock. */
final class MonotonicStopwatch implements StopwatchInterface
{
    public function start(): StopwatchRunningInterface
    {
        return new MonotonicRunningStopwatch(hrtime(true));
    }
}
