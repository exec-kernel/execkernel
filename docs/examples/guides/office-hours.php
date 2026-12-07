<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build(
    dateTimeEvaluator: new DateTimeEvaluator('Europe/Madrid'),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('office-hours');
$start = (new DateTimeImmutable('2026-12-07T08:59:00+01:00'))->getTimestamp();
$state = $engine->start(
    $graph, 'en', new Context(['delivery_available' => true]),
    timestamp: $start,
)->state;

foreach (['08:59:00', '09:00:00', '17:00:59', '17:01:00'] as $time) {
    $instant = (new DateTimeImmutable("2026-12-07T{$time}+01:00"))->getTimestamp();
    $payload = $engine->getPayload($graph, $state, 'en', timestamp: $instant);
    foreach ($payload['edges'] as $edge) {
        if ($edge['id'] === 20) {
            echo $time, ' ', $edge['availability'], PHP_EOL;
        }
    }
}
