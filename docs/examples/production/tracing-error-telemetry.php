<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ArrayExecKernelLogger;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\PsrLoggerErrorTelemetryEmitter;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;

if (!class_exists(ExecKernelFactory::class)) {
    require __DIR__ . '/vendor/autoload.php';
}

function tracingErrorTelemetryExample(string $graphPath): array
{
    $definition = json_decode(file_get_contents($graphPath), true, 512, JSON_THROW_ON_ERROR);
    $graph = (new ArrayGraphLoader($definition))->load('learning-path');
    $diagnostics = new ArrayExecKernelLogger();
    $errors = new ArrayExecKernelLogger();
    $limiter = new RateLimitedErrorTelemetryEmitter(
        new PsrLoggerErrorTelemetryEmitter($errors),
        windowSeconds: 5, maxPerSession: 50,
    );
    $engine = (new ExecKernelFactory())->build(
        logger: $diagnostics, errorTelemetryEmitter: $limiter,
    );
    $start = $engine->start(
        $graph, 'en', new Context(['practiceEnabled' => false]),
        sessionId: 'learning-error-session', timestamp: 1700000000,
        operationId: 'learning-start',
    );
    $rejection = null;
    try {
        $engine->choose(
            $graph, $start->state, 102, 'en',
            sessionId: 'learning-error-session', timestamp: 1700000005,
            operationId: 'practice-rejected',
        );
    } catch (ForbiddenEdgeException $failure) {
        $rejection = $failure->ekCode;
    }

    $related = array_values(array_filter($diagnostics->entries(),
        static fn (array $row): bool => ($row['context']['operation_id'] ?? null) === 'practice-rejected'));
    $safeProjection = ErrorTelemetryEventBuilder::build(
        'EK-SEC-NAV-002',
        'A private exception message',
        ['node_id' => 10, 'edge_id' => 102, 'password' => 'private-value',
            'customer' => ['email' => 'person@example.test']],
        sessionId: 'learning-error-session', timestamp: 1700000005,
    );

    return [
        'rejection' => $rejection,
        'diagnostic_records' => $related,
        'error_records' => $errors->entries(),
        'limiter_statistics' => $limiter->statistics(),
        'safe_application_error_projection' => $safeProjection,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 2) {
        throw new InvalidArgumentException('Usage: php tracing-error-telemetry.php graph.json');
    }
    echo json_encode(tracingErrorTelemetryExample($argv[1]),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
