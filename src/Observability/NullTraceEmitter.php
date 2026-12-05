<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class NullTraceEmitter implements TraceEmitterInterface
{
    /**
     * Ignore trace payloads in the null emitter.
     *
     * @param array<string, mixed> $trace
     */
    public function emit(array $trace): void
    {
    }

    /**
     * Return the fixed trace level for the null emitter.
     */
    public function level(): string
    {
        return TraceLevel::BASIC;
    }

    /**
     * Indicate that no events should be emitted.
     *
     * @param string $event Trace event name.
     */
    public function shouldEmit(string $event): bool
    {
        return false;
    }

    /**
     * Return the current trace identifier if available.
     */
    public function getCurrentTraceId(): ?string
    {
        return null;
    }

    /**
     * Return the current span identifier if available.
     */
    public function getCurrentSpanId(): ?string
    {
        return null;
    }
}
