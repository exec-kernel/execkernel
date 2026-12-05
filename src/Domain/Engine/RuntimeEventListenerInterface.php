<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface RuntimeEventListenerInterface
{
    public function subscribe(FlowEventsDispatcher $dispatcher): void;
}
