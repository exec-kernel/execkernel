<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(ttl: 3600, idleTtl: 900),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$store = new FilesystemSessionStore(__DIR__ . '/var/sessions');

$start = 1700000000;
$state = $engine->start($graph, 'en', new Context([]), timestamp: $start)->state;
$id = 'expiry-' . bin2hex(random_bytes(8));
$store->save($id, $state);

try {
    $engine->resume($graph, $store->load($id), 'en', timestamp: $start + 900);
} catch (SessionExpiredException $e) {
    echo get_class($e), PHP_EOL;
}

echo $store->load($id) === null ? 'deleted' : 'still stored', PHP_EOL;
$store->delete($id);
