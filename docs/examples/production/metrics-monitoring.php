<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ErrorRateMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\ThroughputMonitor;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\InMemory;

if (!class_exists(ExecKernelFactory::class)) {
    require __DIR__ . '/vendor/autoload.php';
}

function metricsMonitoringExample(string $graphPath): array
{
    $definition = json_decode(file_get_contents($graphPath), true, 512, JSON_THROW_ON_ERROR);
    $graph = (new ArrayGraphLoader($definition))->load('learning-path');

    $registry = new CollectorRegistry(new InMemory(), false);
    $metrics = new PrometheusMetricsAdapter($registry, maxSeriesPerMetric: 128);
    $engine = (new ExecKernelFactory())->build(metricsCollector: $metrics);

    $sink = new InMemoryMonitorTelemetrySink(capacity: 100);
    $errorRate = new ErrorRateMonitor(
        thresholdRate: 0.25, minSamples: 2, countedEvents: ['choose'],
        sink: $sink, windowSize: 20,
    );
    $throughput = new ThroughputMonitor(
        intervalSeconds: 60, thresholdCount: 2,
        eventNames: ['choose'], sink: $sink,
    );
    $engine->addMonitor($errorRate);
    $engine->addMonitor($throughput);

    $start = $engine->start(
        $graph, 'en', new Context(['practiceEnabled' => false]),
        sessionId: 'learning-metrics-session', timestamp: 1700000000,
    );
    $rejection = null;
    try {
        $engine->choose(
            $graph, $start->state, 102, 'en',
            sessionId: 'learning-metrics-session', timestamp: 1700000005,
        );
    } catch (ForbiddenEdgeException $failure) {
        $rejection = $failure->ekCode;
    }
    $guide = $engine->choose(
        $graph, $start->state, 101, 'en',
        sessionId: 'learning-metrics-session', timestamp: 1700000010,
    );

    $selectedNames = [
        'ek_navigation_attempts_total', 'ek_navigation_success_total',
        'ek_navigation_blocked_total', 'ek_navigation_total',
        'ek_session_started_total', 'ek_session_finished_total',
        'ek_session_active_total', 'ek_session_duration_seconds_sum',
        'ek_session_duration_seconds_count',
    ];
    $samples = [];
    foreach ($registry->getMetricFamilySamples() as $family) {
        foreach ($family->getSamples() as $sample) {
            if (in_array($sample->getName(), $selectedNames, true)) {
                $samples[] = [
                    'name' => $sample->getName(),
                    'labels' => array_combine(
                        array_merge($family->getLabelNames(), $sample->getLabelNames()),
                        $sample->getLabelValues(),
                    ),
                    'value' => (float) $sample->getValue(),
                ];
            }
        }
    }

    return [
        'scope' => 'one registry and two monitor objects in this PHP execution',
        'rejection' => $rejection,
        'final_node' => $guide->state->currentNodeId,
        'samples' => $samples,
        'error_rate' => $errorRate->stats(),
        'throughput' => $throughput->currentWindow(),
        'monitor_metrics' => $sink->metrics(),
        'monitor_events' => $sink->events(),
        'dropped_adapter_series' => $metrics->droppedSeries(),
        'prometheus_text' => (new RenderTextFormat())->render($registry->getMetricFamilySamples()),
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 2) {
        throw new InvalidArgumentException('Usage: php metrics-monitoring.php graph.json');
    }
    echo json_encode(metricsMonitoringExample($argv[1]),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
