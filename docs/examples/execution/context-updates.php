<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

// Place learning-path.json beside this file. Optional first argument: en or es.
$lang = $argv[1] ?? 'en';
$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build();
$state = $engine->start($graph, $lang, new Context([
    'practiceEnabled' => false,
    'topic' => 'graphs',
]))->state;
$original = $state->toArray();

$updates = new Context(['practiceEnabled' => true]);
$preview = $engine->getPayload($graph, $state, $lang, contextUpdates: $updates);
$withoutDraft = $engine->getPayload($graph, $state, $lang);
$chosen = $engine->choose($graph, $state, 102, $lang, contextUpdates: $updates);

// This is a separate attempt from the original state, not a choice from the terminal.
$rejectedUpdates = new Context(['practiceEnabled' => false, 'topic' => 'conditions']);
$rejection = null;
try {
    $engine->choose($graph, $state, 102, $lang, contextUpdates: $rejectedUpdates);
} catch (ForbiddenEdgeException $error) {
    $rejection = [
        'ek_code' => $error->ekCode,
        'rule' => $error->rule,
        'reason' => $error->reason,
        'blocked_ek_code' => $error->blockedEkCode,
    ];
}

echo json_encode([
    'original_state' => $original,
    'preview_with_update' => $preview,
    'preview_without_update' => $withoutDraft,
    'accepted_state' => $chosen->state->toArray(),
    'rejection' => $rejection,
    'state_after_rejection' => $state->toArray(),
    'original_state_unchanged' => $state->toArray() === $original,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
