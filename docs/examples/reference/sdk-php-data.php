<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;
use ExecKernel\Builders\SessionSnapshotBuilder;
use ExecKernel\Serializer\PayloadHydrator;
use ExecKernel\Serializer\StateSerializer;

$original = ContextBuilder::from(['reviewed' => false]);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(7)
    ->withContext($original->with('reviewed', true))
    ->toArray();

$payload = [
    'type' => 'node',
    'node_id' => 4,
    'title' => 'Review the record',
    'edges' => [['id' => 7, 'label' => 'Confirm']],
];
$state = (new PayloadHydrator())->hydrateSessionState([
    'session_id' => 'reference-session',
    'node_id' => 4,
    'context' => $original->toArray(),
    'payload' => $payload,
]);
$restored = StateSerializer::decode(StateSerializer::encode($state));
$snapshot = SessionSnapshotBuilder::fromArray([
    'sessionId' => $state->sessionId,
    'state' => ['current_node' => $state->nodeId],
    'payload' => $payload,
])->toArray();

echo json_encode([
    'original' => $original->toArray(),
    'choice' => $choice,
    'restoredTitle' => $restored->payload?->title,
    'snapshot' => $snapshot,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
