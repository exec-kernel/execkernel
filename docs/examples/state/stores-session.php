<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\FilesystemSessionStore;

require __DIR__ . '/vendor/autoload.php';

$directory = $argv[1] ?? __DIR__ . '/var/sessions';
$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build();
$sessionId = 'learning-session';
$started = $engine->start(
    $graph,
    'en',
    new Context(['practiceEnabled' => true]),
    sessionId: $sessionId,
    timestamp: 1700000000,
    deferEvents: true,
);

// The two stores are alternatives compared with the same state.
$memory = new InMemorySessionStore();
$files = new FilesystemSessionStore($directory);
try {
    $inMemory = $memory->save($sessionId, $started->state);
    $onDisk = $files->save($sessionId, $started->state);
    if (!$inMemory->persisted || !$onDisk->persisted) {
        throw new RuntimeException('Session storage was not confirmed.');
    }
} catch (Throwable $error) {
    $started->eventBatch?->discard();
    throw $error;
}
$started->eventBatch?->publish();

$memoryCopy = $memory->load($sessionId);
$newMemory = (new InMemorySessionStore())->load($sessionId);
$recovered = (new FilesystemSessionStore($directory))->load($sessionId);
if ($recovered === null) {
    throw new RuntimeException('The saved session is missing.');
}

// A later request supplies the same graph revision and the saved state.
$resumed = $engine->resume(
    $graph,
    $recovered,
    'en',
    sessionId: $sessionId,
    timestamp: 1700000060,
);

echo json_encode([
    'memory_same_instance' => $memoryCopy?->currentNodeId,
    'memory_new_instance' => $newMemory?->currentNodeId,
    'filesystem_new_instance' => $recovered->currentNodeId,
    'same_state' => $recovered->toArray() === $started->state->toArray(),
    'resumed_options' => array_column($resumed->payload['edges'], 'id'),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
