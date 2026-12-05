<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/revisions-file-lock.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\LockingSessionStore;

$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$directory = sys_get_temp_dir() . '/ek-revisions-' . bin2hex(random_bytes(6));
$backing = new FilesystemSessionStore($directory . '/states');
$store = new LockingSessionStore($backing, new RevisionsFileLock($directory . '/locks'));
$engine = (new ExecKernelFactory())->build(
    timeProvider: FixedTimeProvider::fromTimestamp(1700000000),
    stateVersioning: new HashStateVersioning($backing),
);
$sessionId = 'learning-session';
$transitions = 0;
$engine->on('engine.transitioned', static function () use (&$transitions): void {
    ++$transitions;
});

try {
    $start = $engine->start($graph, 'en', new Context(['practiceEnabled' => true]), deferEvents: true);
    $created = $store->createIfAbsent($sessionId, $start->state);
    if (!$created->persisted) {
        $start->eventBatch?->discard();
        throw new RuntimeException('The initial session was not saved.');
    }
    $start->eventBatch?->publish();

    // Two requests read the same persisted state before either writes.
    $stateA = $store->load($sessionId) ?? throw new RuntimeException('Session missing.');
    $stateB = $store->load($sessionId) ?? throw new RuntimeException('Session missing.');
    $hashA = $store->getStateHash($stateA);
    $hashB = $store->getStateHash($stateB);

    $candidateA = $engine->choose(
        $graph, $stateA, 101, 'en',
        sessionId: $sessionId, expectedStateHash: $hashA, deferEvents: true,
    );
    $candidateB = $engine->choose(
        $graph, $stateB, 102, 'en',
        sessionId: $sessionId, expectedStateHash: $hashB, deferEvents: true,
    );

    $savedA = $store->saveWithExpectedHash($sessionId, $candidateA->state, $hashA);
    if (!$savedA->persisted) {
        $candidateA->eventBatch?->discard();
        $candidateB->eventBatch?->discard();
        throw new RuntimeException('The first choice was not saved.');
    }
    $candidateA->eventBatch?->publish();

    $conflictCode = null;
    try {
        $store->saveWithExpectedHash($sessionId, $candidateB->state, $hashB);
    } catch (SessionPersistenceConflictException $error) {
        $conflictCode = $error->ekCode;
    } finally {
        $candidateB->eventBatch?->discard();
    }
    if ($conflictCode === null) {
        throw new RuntimeException('Expected the stale write to be rejected.');
    }

    $latest = $store->load($sessionId) ?? throw new RuntimeException('Session missing.');
    echo json_encode([
        'same_initial_hash' => $hashA === $hashB,
        'candidate_nodes' => [$candidateA->state->currentNodeId, $candidateB->state->currentNodeId],
        'first_write_persisted' => $savedA->persisted,
        'second_write_error' => $conflictCode,
        'reloaded_node' => $latest->currentNodeId,
        'reloaded_history' => $latest->history->edges(),
        'published_transitions' => $transitions,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    // Cleanup belongs to this isolated demonstration, after all operations have ended.
    foreach (glob($directory . '/states/*') ?: [] as $path) unlink($path);
    foreach (glob($directory . '/locks/*') ?: [] as $path) unlink($path);
    if (is_dir($directory . '/states')) rmdir($directory . '/states');
    if (is_dir($directory . '/locks')) rmdir($directory . '/locks');
    if (is_dir($directory)) rmdir($directory);
}
