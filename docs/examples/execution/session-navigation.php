<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

// Place learning-path.json beside this file. Optional first argument: en or es.
$lang = $argv[1] ?? 'en';
$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build();

$started = $engine->start($graph, $lang, new Context(['practiceEnabled' => true]));
$state = $started->state;
$initialState = $state->toArray();
$refreshed = $engine->getPayload($graph, $state, $lang);

$chosen = $engine->choose($graph, $state, 101, $lang);
$state = $chosen->state;
$payload = $chosen->payload;

// This array round trip represents a trusted server-side snapshot, not a browser input.
$snapshot = $state->toArray();
$restoredState = SessionState::fromArray($snapshot);
$resumed = $engine->resume($graph, $restoredState, $lang);

echo json_encode([
    'initial_state' => $initialState,
    'initial_payload' => $started->payload,
    'refreshed_payload' => $refreshed,
    'chosen_state' => $state->toArray(),
    'chosen_payload' => $payload,
    'resumed_state' => $resumed->state->toArray(),
    'resumed_payload' => $resumed->payload,
    'original_state_unchanged' => $started->state->toArray() === $initialState,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
