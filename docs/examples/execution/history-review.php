<?php
declare(strict_types=1);

// Place this file and history-review.json beside your project's vendor directory.
require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$lang = $argv[1] ?? 'en';
$timestamp = 1_700_000_000;
$graph = (new JsonGraphLoader())->load(__DIR__ . '/history-review.json');
$engine = (new ExecKernelFactory())->build(
    timeProvider: FixedTimeProvider::fromTimestamp($timestamp),
);

// This projection is for comparing the choices an application receives.
function historyReviewView(SessionState $state, array $payload, ?Context $proposal = null): array
{
    return [
        'node_id' => $state->currentNodeId,
        'title' => $payload['title'],
        'stored_context' => $state->context->all(),
        'proposed_context' => $proposal?->all(),
        'history' => $state->history->toArray(),
        'choices' => array_map(
            static fn (array $edge): array => [
                'id' => $edge['id'],
                'availability' => $edge['availability'],
                'disabled_reason' => $edge['disabled_reason'],
            ],
            $payload['edges'] ?? [],
        ),
        'outputs' => $payload['outputs'] ?? [],
    ];
}

$start = $engine->start(
    $graph, $lang, context: new Context(['readyToSend' => false]),
    timestamp: $timestamp,
);
$observations = ['start' => historyReviewView($start->state, $start->payload)];

// Guided checks go through node 15; both routes then reach checklist node 20.
$guided = $engine->choose($graph, $start->state, 201, $lang, timestamp: $timestamp);
$checklist = $engine->choose($graph, $guided->state, 206, $lang, timestamp: $timestamp);
$returned = $engine->choose($graph, $checklist->state, 203, $lang, timestamp: $timestamp);
$state = $returned->state;
$observations['guided_return'] = historyReviewView($state, $returned->payload);

// The application has now validated the request data.
// Previewing these proposed values does not change $state.
$updates = new Context(['readyToSend' => true]);
$preview = $engine->getPayload(
    $graph, $state, $lang, timestamp: $timestamp, contextUpdates: $updates,
);
$observations['guided_ready_preview'] = historyReviewView($state, $preview, $updates);

// Send the values again when choosing. Keep the accepted result.
$finished = $engine->choose(
    $graph, $state, 204, $lang, contextUpdates: $updates, timestamp: $timestamp,
);
$observations['finished'] = historyReviewView($finished->state, $finished->payload);

// An independent session takes the quick route and accepts the validated
// value while returning. It visited node 20 but never selected edge 201.
$quickStart = $engine->start(
    $graph, $lang, context: new Context(['readyToSend' => false]),
    timestamp: $timestamp,
);
$quick = $engine->choose($graph, $quickStart->state, 202, $lang, timestamp: $timestamp);
$quickReturn = $engine->choose(
    $graph, $quick->state, 203, $lang, contextUpdates: $updates, timestamp: $timestamp,
);
$observations['quick_ready_return'] = historyReviewView($quickReturn->state, $quickReturn->payload);

echo json_encode($observations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
