<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/**
 * Failure boundary for every interaction with optional tracing.
 * This does not define sampling, trace identity or export durability.
 */
final class SafeTraceAdapter implements TraceEmitterInterface, TraceContextProviderInterface
{
    private ObservationFailureReporter $failures;

    private function __construct(private readonly TraceAdapterInterface $inner,?callable $failureObserver)
    {
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    public static function wrap(?TraceAdapterInterface $adapter,?callable $failureObserver=null): TraceAdapterInterface
    {
        if ($adapter === null) {
            return new NullTraceEmitter();
        }
        if ($adapter instanceof self || $adapter instanceof NullTraceEmitter) {
            return $adapter;
        }
        return new self($adapter,$failureObserver);
    }

    public function captureTraceContext():array
    {
        if ($this->inner instanceof TraceContextProviderInterface) {
            try { return TraceIdentity::fields($this->inner->captureTraceContext()); }
            catch (\Throwable $failure) { $this->failures->report('trace','capture',$failure);return []; }
        }
        return TraceIdentity::fields([
            'trace_id'=>$this->getCurrentTraceId(),'span_id'=>$this->getCurrentSpanId(),
        ]);
    }

    public function emit(array $trace): void
    {
        if ($this->failures->isReporting()) { return; }
        try {
            $this->inner->emit($trace);
        } catch (\Throwable $failure) {
            $this->failures->report('trace','emit',$failure);
            // Optional tracing must not interrupt the operation.
        }
    }

    public function level(): string
    {
        try {
            return $this->inner->level();
        } catch (\Throwable $failure) {
            $this->failures->report('trace','level',$failure);
            return TraceLevel::BASIC;
        }
    }

    public function shouldEmit(string $event): bool
    {
        try {
            return $this->inner->shouldEmit($event);
        } catch (\Throwable $failure) {
            $this->failures->report('trace','shouldEmit',$failure);
            return false;
        }
    }

    public function getCurrentTraceId(): ?string
    {
        try {
            return $this->inner->getCurrentTraceId();
        } catch (\Throwable $failure) {
            $this->failures->report('trace','getCurrentTraceId',$failure);
            return null;
        }
    }

    public function getCurrentSpanId(): ?string
    {
        try {
            return $this->inner->getCurrentSpanId();
        } catch (\Throwable $failure) {
            $this->failures->report('trace','getCurrentSpanId',$failure);
            return null;
        }
    }
}
