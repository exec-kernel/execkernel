<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Observability\OpenTelemetryErrorEmitter;
use ExecKernel\Observability\OpenTelemetryTraceAdapter;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\TraceLevel;
use OpenTelemetry\API\Trace\TracerInterface;

if (!class_exists(ExecKernelFactory::class)) {
    require __DIR__ . '/vendor/autoload.php';
}

/**
 * The application supplies a recording tracer with its SDK/exporter configured.
 * This function does not install an exporter or create an incoming trace parent.
 */
function tracingOpenTelemetryEngine(TracerInterface $tracer, ?callable $onFailure = null): ExecKernel
{
    $trace = new OpenTelemetryTraceAdapter(
        $tracer, level: TraceLevel::DETAILED, failureObserver: $onFailure,
    );
    $errors = new RateLimitedErrorTelemetryEmitter(
        new OpenTelemetryErrorEmitter($tracer, failureObserver: $onFailure),
        windowSeconds: 5, maxPerSession: 50, failureObserver: $onFailure,
    );
    return (new ExecKernelFactory())->build(
        traceEmitter: $trace, errorTelemetryEmitter: $errors,
    );
}
