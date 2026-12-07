<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/webhook-dispatcher.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Webhooks\AsyncWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\InMemoryWebhookQueue;
use ExecKernel\Infrastructure\Webhooks\WebhookConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\SessionStore\FilesystemSessionStore;

// Arguments: language (en|es), mode (direct|queued), total attempts (1 by default).
$lang = $argv[1] ?? 'en';
$mode = $argv[2] ?? 'direct';
$maxAttempts = isset($argv[3]) ? (int) $argv[3] : 1;
if (!in_array($lang, ['en', 'es'], true) || !in_array($mode, ['direct', 'queued'], true)) {
    throw new InvalidArgumentException('Use en|es and direct|queued.');
}
$secret = getenv('WEBHOOK_SECRET');
if (!is_string($secret) || $secret === '') {
    throw new RuntimeException('Set WEBHOOK_SECRET for both sender and receiver.');
}

$definition = json_decode(
    file_get_contents(__DIR__ . '/webhook-graph.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$definition['webhooks'][0] = WebhookConfig::fromArray(
    $definition['webhooks'][0] + ['secret' => $secret],
)->toArray();
$graph = (new ArrayGraphLoader($definition))->load('review-notice');

$sender = createWebhookDispatcher($maxAttempts);
$queue = new InMemoryWebhookQueue();
$delivery = $mode === 'queued' ? new AsyncWebhookDispatcher($queue) : $sender;
$failures = [];
$engine = (new ExecKernelFactory())->build();
$engine->attachRuntimeListener(new WebhookRuntimeListener(
    $graph,
    $delivery,
    failureObserver: static function (array $failure) use (&$failures): void {
        $failures[] = $failure;
    },
));

// This local example uses a single writer and a separate, temporary store.
$store = new FilesystemSessionStore(__DIR__ . '/var/webhook-sessions');
$confirm = static function (EngineResult $result) use ($store): void {
    try {
        $saved = $store->save('review-42', $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('Session was not confirmed.');
        }
    } catch (Throwable $failure) {
        $result->eventBatch?->discard();
        throw $failure;
    }
    $result->eventBatch?->publish();
};

// Fixed identifiers and timestamps keep the recorded request easy to compare.
// Real applications supply identifiers for their own session and operation.
$started = $engine->start(
    $graph,
    $lang,
    new Context(['reference' => 'REQ-42']),
    sessionId: 'review-42',
    timestamp: 1767225600,
    operationId: 'review-42-start',
    deferEvents: true,
);
$confirm($started);
$completed = $engine->choose(
    $graph,
    $started->state,
    101,
    $lang,
    sessionId: 'review-42',
    timestamp: 1767225601,
    operationId: 'review-42-complete',
    deferEvents: true,
);
$confirm($completed);

echo json_encode([
    'stage' => $mode === 'queued' ? 'enqueued' : 'direct_call_returned',
    'node' => $completed->state->currentNodeId,
    'queued_messages' => count($queue->items()),
    'listener_failures' => $failures,
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";

if ($mode === 'queued') {
    // A one-shot demonstration of application processing. items() does not
    // remove or acknowledge messages, and this in-memory queue is not durable.
    foreach ($queue->items() as $item) {
        $sender->dispatch($item['config'], $item['payload']);
        echo json_encode([
            'stage' => 'http_accepted',
            'delivery_id' => $item['payload']['delivery_id'],
        ], JSON_THROW_ON_ERROR), "\n";
    }
}
exit($failures === [] ? 0 : 1);
