<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class NullStopwatch implements StopwatchInterface, StopwatchRunningInterface
{
    public function start(): StopwatchRunningInterface
    {
        return $this;
    }

    public function elapsedMs(): float
    {
        return 0.0;
    }
}
