<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\InMemory;

$registry = new CollectorRegistry(new InMemory(), false);
$engine = (new ExecKernelFactory())->build(metricsCollector: new PrometheusMetricsAdapter($registry));
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]), sessionId: 'order-1')->state;
try {
    $engine->choose($graph, $state, 20, 'en', sessionId: 'order-1');
} catch (ForbiddenEdgeException) {
}
$engine->choose($graph, $state, 10, 'en', sessionId: 'order-1');

$text = (new RenderTextFormat())->render($registry->getMetricFamilySamples());
foreach (explode("\n", $text) as $line) {
    if (preg_match('/^ek_navigation_(attempts|success|blocked)_total/', $line)) {
        echo $line, PHP_EOL;
    }
}
