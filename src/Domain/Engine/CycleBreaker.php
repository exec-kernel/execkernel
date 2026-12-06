<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Session\History;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;

final class CycleBreaker
{
    private ErrorTelemetryEmitterInterface $errorTelemetryEmitter;
    private MetricsAdapterInterface $metricsCollector;

    public function __construct(
        private readonly FlowEventsDispatcher $dispatcher,
        ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?MetricsAdapterInterface $metricsCollector = null,
    ) {
        $this->errorTelemetryEmitter = RateLimitedErrorTelemetryEmitter::wrap($errorTelemetryEmitter);
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
        \ExecKernel\Observability\RuntimeMetricsListener::install($dispatcher,$this->metricsCollector);
    }

    public function usesDispatcher(FlowEventsDispatcher $dispatcher): bool
    {
        return $this->dispatcher === $dispatcher;
    }

    /** Pure predicate shared by presentation and actual navigation. */
    public function violation(int $edgeId, History $history): ?CycleBreakerViolationException
    {
        return $history->hasEdge($edgeId) ? new CycleBreakerViolationException($edgeId) : null;
    }

    public function assertEdgeAllowed(
        int $edgeId,
        History $history,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void
    {
        // Hook points (no logging): navigation.cycle.check → navigation.cycle.detected.
        $this->dispatcher->dispatch('navigation.cycle.check', [
            'edge' => $edgeId,
            'history' => $history->edges(),
        ], $flowId, $sessionId, $timestamp);

        $exception = $this->violation($edgeId, $history);
        if ($exception !== null) {
            $this->dispatcher->dispatch('navigation.cycle.detected', [
                'edge' => $edgeId,
                'history' => $history->edges(),
                'ek_code' => $exception->ekCode,
            ], $flowId, $sessionId, $timestamp);
            $this->emitErrorTelemetry($exception, $flowId, $sessionId, $timestamp);
            throw $exception;
        }
    }

    public function cloneForReplay(FlowEventsDispatcher $dispatcher): self
    {
        return new self($dispatcher);
    }

    private function emitErrorTelemetry(
        CycleBreakerViolationException $exception,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        $event = ErrorTelemetryEventBuilder::build(
            $exception->ekCode,
            $exception->getMessage(),
            $exception->context,
            $flowId,
            $sessionId,
            $timestamp,
        );

        $this->safeErrorTelemetry($event);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function safeErrorTelemetry(array $event): void
    {
        try {
            $event=\ExecKernel\Observability\ErrorTelemetrySanitizer::sanitizeEvent($event);
            $this->dispatcher->observe('error','diagnostic',$event,
                fn(array $data)=>$this->errorTelemetryEmitter->emit($data));
        } catch (\Throwable) {
            // Telemetry must never affect cycle checks.
        }
    }


}
