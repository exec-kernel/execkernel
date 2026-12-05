<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\HistoryOverflowPolicy;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Exception\HistoryLimitExceededException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

require __DIR__ . '/vendor/autoload.php';

$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(ttl: 300),
    historyOverflowPolicy: HistoryOverflowPolicy::REJECT,
);
$startedAt = 1700000000;
$state = $engine->start(
    $graph,
    'en',
    new Context(['practiceEnabled' => true]),
    timestamp: $startedAt,
)->state;
$store = new InMemorySessionStore();
$store->save('learning-session', $state);

$before = $engine->resume($graph, $state, 'en', timestamp: $startedAt + 299);
$expiredView = $engine->getPayload($graph, $state, 'en', timestamp: $startedAt + 300);
$rejections = [];
foreach ([
    'resume' => fn () => $engine->resume($graph, $state, 'en', timestamp: $startedAt + 300),
    'choose' => fn () => $engine->choose($graph, $state, 101, 'en', timestamp: $startedAt + 300),
] as $operation => $call) {
    try {
        $call();
        throw new RuntimeException('An expired session was unexpectedly accepted.');
    } catch (SessionExpiredException $error) {
        $rejections[$operation] = [
            'code' => $error->ekCode,
            'reason' => $error->context['reason'],
        ];
    }
}

$stillStored = $store->load('learning-session') !== null;
$store->delete('learning-session');

// Isolate the collection limit; these IDs are not a recorded navigation path.
$history = new History(
    nodes: range(1, PerformanceBudget::HISTORY_MAX_LENGTH),
    overflowPolicy: HistoryOverflowPolicy::REJECT,
);
try {
    $history->withNode(PerformanceBudget::HISTORY_MAX_LENGTH + 1);
    throw new RuntimeException('The history limit was unexpectedly exceeded.');
} catch (HistoryLimitExceededException $error) {
    $historyRejection = [
        'code' => $error->ekCode,
        'attempted_entries' => $error->context['entries'],
        'retained_entries' => count($history->nodes()),
    ];
}

echo json_encode([
    'before_deadline_node' => $before->state->currentNodeId,
    'expired_options_enabled' => array_column($expiredView['edges'], 'enabled'),
    'expired_options_reason' => array_column($expiredView['edges'], 'disabled_reason'),
    'rejections' => $rejections,
    'stored_after_expiration' => $stillStored,
    'stored_after_delete' => $store->load('learning-session') !== null,
    'history_rejection' => $historyRejection,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
