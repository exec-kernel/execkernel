<?php
declare(strict_types=1);

// Place this file and history-review.json beside your project's vendor directory.
require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$lang = $argv[1] ?? 'en';
$timestamp = 1_700_000_000;
$graph = (new JsonGraphLoader())->load(__DIR__ . '/history-review.json');
$engine = (new ExecKernelFactory())->build(
    timeProvider: FixedTimeProvider::fromTimestamp($timestamp),
);
$state = $engine->start(
    $graph, $lang, context: new Context(['readyToSend' => false]),
    timestamp: $timestamp,
)->state;

// Each accepted edge is new, even though the third returns to node 10.
$state = $engine->choose($graph, $state, 201, $lang, timestamp: $timestamp)->state;
$state = $engine->choose($graph, $state, 206, $lang, timestamp: $timestamp)->state;
$state = $engine->choose($graph, $state, 203, $lang, timestamp: $timestamp)->state;
$before = $state->toArray();
$payload = $engine->getPayload($graph, $state, $lang, timestamp: $timestamp);

$rejection = null;
try {
    // The attempted context update must also remain unaccepted.
    $state = $engine->choose(
        $graph, $state, 201, $lang,
        contextUpdates: new Context(['readyToSend' => true]),
        timestamp: $timestamp,
    )->state;
} catch (CycleBreakerViolationException $error) {
    $rejection = [
        'ek_code' => $error->ekCode,
        'edge_id' => $error->context['edge_id'],
    ];
}
$after = $state->toArray();

// The application's validated data can accompany a different, unused exit.
$finished = $engine->choose(
    $graph, $state, 204, $lang,
    contextUpdates: new Context(['readyToSend' => true]),
    timestamp: $timestamp,
);

echo json_encode([
    'before_repeat' => $before,
    'choices_before_repeat' => $payload['edges'],
    'rejection' => $rejection,
    'after_rejection' => $after,
    'finished' => [
        'state' => $finished->state->toArray(),
        'payload' => $finished->payload,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
