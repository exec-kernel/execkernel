<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class MonotonicRunningStopwatch implements StopwatchRunningInterface
{
    public function __construct(private readonly int|float $startedAt) {}

    public function elapsedMs(): float
    {
        return (hrtime(true)-$this->startedAt)/1_000_000;
    }
}
