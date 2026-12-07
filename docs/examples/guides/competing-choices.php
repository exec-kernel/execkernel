<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/RevisionsFileLock.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\LockingSessionStore;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$store = new LockingSessionStore(
    new FilesystemSessionStore(__DIR__ . '/var/sessions'),
    new RevisionsFileLock(__DIR__ . '/var/locks'),
);

$id = 'order-' . bin2hex(random_bytes(8));
$store->createIfAbsent($id, $engine->start($graph, 'en', new Context(['delivery_available' => true]))->state);

// Two requests read the same state
$before = $store->load($id);
$hash = $store->getStateHash($before);

$a = $engine->choose($graph, $before, 10, 'en')->state;
$b = $engine->choose($graph, $before, 20, 'en')->state;

$store->saveWithExpectedHash($id, $a, $hash);

try {
    $store->saveWithExpectedHash($id, $b, $hash);
} catch (SessionPersistenceConflictException $e) {
    echo 'Conflict, stored node: ', $store->load($id)->currentNodeId, PHP_EOL;
}
