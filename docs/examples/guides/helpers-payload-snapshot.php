<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;
use ExecKernel\Builders\SessionSnapshotBuilder;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Serializer\StateSerializer;

function viewFor(SessionStateDTO $state): array
{
    $payload = $state->payload;
    if ($payload instanceof NodePayloadDTO) {
        return [
            'heading' => $payload->title ?? '',
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['label'] ?? $edge['labels'][0]['text'] ?? (string) $edge['id'],
                'enabled' => ($edge['enabled'] ?? true) !== false,
            ], $payload->edges),
        ];
    }
    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        $links = [];
        foreach ($payload->outputs as $output) {
            if (($output['type'] ?? null) === 'content' && is_string($output['content'] ?? null)) {
                $messages[] = $output['content'];
            }
            if (in_array($output['type'] ?? null, ['url', 'redirect'], true)
                && is_string($output['url'] ?? null)) {
                $links[] = ['label' => $output['label'] ?? $output['url'], 'url' => $output['url']];
            }
        }
        return ['heading' => $payload->title ?? '', 'messages' => $messages, 'links' => $links];
    }
    throw new RuntimeException('No displayable payload.');
}

$graphDirectory = $argv[1] ?? __DIR__ . '/graphs';
$sessionDirectory = $argv[2] ?? __DIR__ . '/var/helper-sessions';
$lang = getenv('EXECKERNEL_LANG') ?: 'en';

$client = new ExecKernelLocalClient(
    ExecKernelLocalBootstrap::fromFilesystem($graphDirectory, $sessionDirectory),
);
$base = ContextBuilder::from(['delivery_available' => false]);
$context = $base->with('delivery_available', true);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(10)
    ->withContext($context)
    ->toArray();

$started = $client->start('delivery-options', $context->toArray(), $lang);
try {
    // The serializer round-trips the SDK's SessionStateDTO.
    $savedJson = StateSerializer::encode($started);

    // A snapshot envelope keeps state and payload as separate siblings.
    $stateFields = json_decode($savedJson, true, 512, JSON_THROW_ON_ERROR);
    $payloadFields = $stateFields['payload'] ?? null;
    unset($stateFields['payload']);
    $snapshot = new SessionSnapshotBuilder(
        sessionId: $started->sessionId,
        state: $stateFields,
        payload: $payloadFields,
        flowId: 'delivery-options',
        lang: $lang,
    );
    $savedEnvelope = $snapshot->toJson();
    $envelope = SessionSnapshotBuilder::fromArray(
        json_decode($savedEnvelope, true, 512, JSON_THROW_ON_ERROR),
    )->toArray();

    $finished = $client->navigate($started, $choice['edge_id'], $choice['context'] ?? []);

    // This decode only recreates the old DTO; the backend remains at the terminal.
    $cached = StateSerializer::decode($savedJson);
    $backend = $client->resume($started->sessionId, $lang);

    echo json_encode([
        'baseContext' => $base->toArray(),
        'request' => $choice,
        'cachedView' => viewFor($cached),
        'backendView' => viewFor($backend),
        'snapshotFields' => array_keys($envelope),
        'snapshotNode' => $envelope['state']['node_id'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $client->destroy($started->sessionId);
}
