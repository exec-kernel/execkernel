<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

// Preview with a new value: $state is not modified
$updates = new Context(['delivery_available' => true]);
$preview = $engine->getPayload($graph, $state, 'en', contextUpdates: $updates);
foreach ($preview['edges'] as $edge) {
    if ($edge['id'] === 20) {
        echo $edge['availability'], PHP_EOL;
    }
}

// Choose: pass the same values again
$state = $engine->choose($graph, $state, 20, 'en', contextUpdates: $updates)->state;

// Serialize and reconstruct the state
$snapshot = $state->toArray();
$resumed = $engine->resume($graph, SessionState::fromArray($snapshot), 'en');
echo $resumed->payload['title'], PHP_EOL;
