<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/**
 * In-process delivery handle. Publishing is not a durable commit or outbox.
 * A caller that persists a result may discard it or publish after successful save.
 */
final class RuntimeEventBatch
{
    private bool $consumed = false;

    /** @internal constructed by FlowEventsDispatcher */
    public function __construct(
        public readonly string $operationId,
        public readonly array $events,
        private readonly \Closure $deliver,
        private readonly \Closure $assertPublishable,
    ) {}

    // EngineResult copies may share the handle, but it cannot be duplicated.
    private function __clone(): void {}

    public function publish(): bool
    {
        if ($this->consumed) {
            return false;
        }
        ($this->assertPublishable)();
        $this->consumed = true;
        ($this->deliver)($this->events);
        return true;
    }

    public function discard(): bool
    {
        if ($this->consumed) {
            return false;
        }
        $this->consumed = true;
        return true;
    }

    public function isConsumed(): bool
    {
        return $this->consumed;
    }
}
