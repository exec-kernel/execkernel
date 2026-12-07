<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

try {
    $state = $engine->choose($graph, $state, 20, 'en')->state;
} catch (ForbiddenEdgeException $e) {
    echo $e->rule, ' / ', $e->reason, PHP_EOL;
}
