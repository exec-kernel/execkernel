<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('review-loop');
$state = $engine->start($graph, 'en', new Context([]))->state;
$state = $engine->choose($graph, $state, 10, 'en')->state;
$state = $engine->choose($graph, $state, 20, 'en')->state; // back at node 1

try {
    $engine->choose($graph, $state, 10, 'en');
} catch (CycleBreakerViolationException $e) {
    echo $e->ekCode, PHP_EOL;
}

echo $engine->choose($graph, $state, 30, 'en')->payload['title'], PHP_EOL;
