<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface EventBridgeInterface
{
    public function publish(ExecKernelEvent $event): void;
}
