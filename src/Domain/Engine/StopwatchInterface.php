<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface StopwatchInterface
{
    public function start(): StopwatchRunningInterface;
}

interface StopwatchRunningInterface
{
    public function elapsedMs(): float;
}
