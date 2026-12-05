<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/versions-reviewed-upgrade.php';
require __DIR__ . '/revisions-file-lock.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\LockingSessionStore;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/versions-expense-1.0.json');
$target = $loader->load(__DIR__ . '/versions-expense-1.1.json');
$clock = FixedTimeProvider::fromTimestamp(1700000000);
$factory = new ExecKernelFactory();
$originalEngine = $factory->build(timeProvider: $clock);
$start = $originalEngine->start($old, 'en', new Context(['costCenter' => 'engineering']));
$before = $originalEngine->choose($old, $start->state, 101, 'en', timestamp: 1700000010)->state;

$directory = sys_get_temp_dir() . '/ek-upgrade-' . bin2hex(random_bytes(6));
$backing = new FilesystemSessionStore($directory . '/states');
$store = new LockingSessionStore($backing, new RevisionsFileLock($directory . '/locks'));
$sessionId = 'expense-session';
$engine = $factory->build(
    timeProvider: $clock,
    versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $target),
    stateVersioning: new HashStateVersioning($backing),
);

try {
    $created = $store->createIfAbsent($sessionId, $before);
    if (!$created->persisted) throw new RuntimeException('The session was not saved.');
    $hash = $store->getStateHash($before);
    $readErrors = [];
    foreach ([
        'getPayload' => fn() => $engine->getPayload($target, $before, 'en', timestamp: 1700000020),
        'resume' => fn() => $engine->resume($target, $before, 'en', timestamp: 1700000020),
    ] as $name => $operation) {
        try {
            $operation();
            throw new RuntimeException('Expected a read-only upgrade to be rejected.');
        } catch (VersionCompatibilityException $error) {
            $readErrors[$name] = $error->context['reason'];
        }
    }

    $result = $engine->choose(
        $target, $before, 201, 'en',
        sessionId: $sessionId, timestamp: 1700000020,
        expectedStateHash: $hash, deferEvents: true,
    );
    try {
        $saved = $store->saveWithExpectedHash($sessionId, $result->state, $hash);
        if (!$saved->persisted) throw new RuntimeException('The upgraded session was not saved.');
    } catch (Throwable $error) {
        $result->eventBatch?->discard();
        throw $error;
    }
    $result->eventBatch?->publish();

    // This second target renames an edge that the old session already traversed.
    $breaking = json_decode(file_get_contents(__DIR__ . '/versions-expense-1.1.json'), true, 512, JSON_THROW_ON_ERROR);
    $breaking['graph_version'] = '1.2.0';
    $breaking['edges'][0]['id'] = 111;
    foreach ($breaking['labels'] as &$label) {
        if ($label['edge_id'] === 101) $label['edge_id'] = 111;
    }
    unset($label);
    $incompatibleTarget = (new ArrayGraphLoader($breaking))->load('expense-approval');
    $incompatibleEngine = $factory->build(
        timeProvider: $clock,
        versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $incompatibleTarget),
    );
    try {
        $incompatibleEngine->choose($incompatibleTarget, $before, 201, 'en', timestamp: 1700000020);
        throw new RuntimeException('Expected the historical edge mismatch to be rejected.');
    } catch (VersionCompatibilityException $error) {
        $historyError = $error->context['reason'];
    }
    $after = $store->load($sessionId) ?? throw new RuntimeException('Session missing.');
    echo json_encode([
        'before' => [
            'graph_version' => $before->graphVersion, 'current_node' => $before->currentNodeId,
            'history_edges' => $before->history->edges(),
        ],
        'read_operations' => $readErrors,
        'after_confirmed_choice' => [
            'graph_version' => $after->graphVersion, 'current_node' => $after->currentNodeId,
            'history_edges' => $after->history->edges(),
            'context' => $after->context->all(),
            'created_at' => $after->createdAt,
            'last_transition_at' => $after->lastTransitionAt,
        ],
        'incompatible_history_error' => $historyError,
        'original_state_unchanged' => $before->graphVersion === '1.0.0' && $before->currentNodeId === 20,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    foreach (glob($directory . '/states/*') ?: [] as $path) unlink($path);
    foreach (glob($directory . '/locks/*') ?: [] as $path) unlink($path);
    if (is_dir($directory . '/states')) rmdir($directory . '/states');
    if (is_dir($directory . '/locks')) rmdir($directory . '/locks');
    if (is_dir($directory)) rmdir($directory);
}
