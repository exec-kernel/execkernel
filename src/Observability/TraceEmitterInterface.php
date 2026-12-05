<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface TraceEmitterInterface extends TraceAdapterInterface
{
    /**
     * Emit a trace event payload.
     *
     * @param array<string, mixed> $trace
     */
    public function emit(array $trace): void;

    /**
     * Return the minimum trace level for emission.
     */
    public function level(): string;

    /**
     * Determine whether a trace event should be emitted.
     *
     * @param string $event Trace event name.
     */
    public function shouldEmit(string $event): bool;
}
