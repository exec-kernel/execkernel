<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use ExecKernel\Application\ExecKernelFacade;
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;
use ExecKernel\Builders\SessionSnapshotBuilder;
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Serializer\StateSerializer;

// Local example: accepts an explicit graph path, uses a disposable store.
// Never point it at real session data; no external effects or HTTP calls.
if ($argc !== 2) {
    fwrite(STDERR, "Usage: php local-quickstart.php graph.json\n");
    exit(4);
}

$raw = file_get_contents($argv[1]);
if ($raw === false) {
    throw new RuntimeException('Graph is not readable.');
}
ExecKernel\Infrastructure\Loader\GraphJsonRootGuard::assertUnique($raw);
$definition = JsonGraphLoader::normalizePayload(json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
$loader = new ArrayGraphLoader($definition, compatibilityMode: CompatibilityMode::STRICT);
$code = $definition['graph_code'];
$engine = (new ExecKernelFactory())->build(timeProvider: FixedTimeProvider::fromTimestamp(1700000000));
$context = ContextBuilder::from(['example' => 1.0]);

// Low-level facade: logical results, not persistent sessions.
$facade = new ExecKernelFacade($engine, $loader);
$first = $facade->start($code, $context->toArray());
$edge = $first->payload['edges'][0]['id'];
$terminal = $facade->next($code, $first->state, $edge);
$view = $facade->resume($code, $terminal->state);

// SDK: a consumer-owned, disposable store.
$store = new InMemorySessionStore();
$adapter = new ExecKernelLocalAdapter($engine, $loader, $store, fn () => 'quickstart-fixture');
$client = new ExecKernelLocalClient($adapter);
$start = $client->start($code, $context->toArray(), 'es');
$debugState = $store->load($start->sessionId)->toArray();
$choice = (new EdgeChoiceBuilder())->withEdgeId($edge)->withContext($context)->toArray();
$end = $client->navigate($start, $choice['edge_id'], $choice['context']);
$restored = $client->resume($end->sessionId, 'es');

$snapshot = SessionSnapshotBuilder::fromArray([
    'session_id' => $end->sessionId,
    'state' => $store->load($end->sessionId)->toArray(),
    'payload' => StateSerializer::toArray($restored)['payload'],
    'lang' => 'es',
]);

echo json_encode([
    'facade_terminal' => $view->state->currentNodeId,
    'sdk_terminal' => $restored->nodeId,
    'is_terminal' => $restored->isTerminal,
    'edge' => $edge,
    'debug_state' => $debugState,
    'snapshot' => $snapshot->toArray(),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION) . PHP_EOL;
