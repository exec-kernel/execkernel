<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\EventBridge;

use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernelEvent;

final class InMemoryEventBridge implements EventBridgeInterface
{
    /** @var list<ExecKernelEvent> */
    private array $events = [];

    public function publish(ExecKernelEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<ExecKernelEvent>
     */
    public function events(): array
    {
        return $this->events;
    }

    public function reset(): void
    {
        $this->events = [];
    }
}
