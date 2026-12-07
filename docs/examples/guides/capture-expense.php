<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Replay\DebugReplayExporter;

$graph = (new JsonGraphLoader())->load(__DIR__ . '/evidence-expense-graph.json');
$lang = $argv[1] ?? 'en';
$startedAt = 1700000000;
$sessionId = 'expense-example';
$dispatcher = new FlowEventsDispatcher();
$clock = FixedTimeProvider::fromTimestamp($startedAt);
$evaluator = new ConditionEvaluator(
    [], $dispatcher, $clock,
    dateTimeEvaluator: new DateTimeEvaluator('UTC'),
    sessionTtlSeconds: null,
);
$navigator = new Navigator($evaluator, new CycleBreaker($dispatcher), $dispatcher);
$engine = new ExecKernel(
    $navigator, new PayloadBuilder(), $dispatcher, timeProvider: $clock,
);
$state = $engine->start(
    $graph, $lang, new Context(['amount' => 0]),
    sessionId: $sessionId, timestamp: $startedAt,
)->state;

$initial = [
    'node_id' => $state->currentNodeId,
    'context' => $state->context->toArray(),
    'timestamp' => $state->updatedAt,
];
$steps = [];
$beforeConfirmation = null;
$beforeAvailability = null;

// A tiny in-memory capture for this example, not a durable history service.
foreach ([[101, ['amount' => 180], 5], [102, ['amount' => 120], 10]] as $number => [$edgeId, $diff, $offset]) {
    $timestamp = $startedAt + $offset;
    $updates = new Context($diff);
    $candidate = $navigator->prepareContextCandidate($state, $updates);
    $view = $navigator->previewEdges($graph, $candidate, $timestamp);
    $available = [];
    foreach ($view as $id => $availability) {
        if ($availability->status === 'available') {
            $available[] = $id;
        }
    }

    $next = $navigator->navigate(
        $graph, $state, $edgeId, $updates, $sessionId, $timestamp,
    );
    $outcomes = $navigator->lastConditionEvaluationTrace();
    foreach ($outcomes as &$outcome) {
        // Runtime duration is not historical decision input.
        unset($outcome['details']['duration_ms']);
    }
    unset($outcome);
    $steps[] = [
        'step_number' => $number,
        'node_before' => $state->currentNodeId,
        'node_after' => $next->currentNodeId,
        'selected_edge' => $edgeId,
        'available_edges' => $available,
        'context_diff' => $diff,
        'timestamp' => $timestamp,
        'evaluated_conditions' => $outcomes,
    ];
    $state = $next;

    if ($number === 0) {
        $beforeConfirmation = (new StateExporter(
            engineVersion: '{{CORE_VERSION}}', sessionId: $sessionId,
        ))->export($graph, $state, $lang);
        $beforeAvailability = $navigator->previewEdges($graph, $state, $timestamp)[102]->status;
    }
}

$exporter = new StateExporter(engineVersion: '{{CORE_VERSION}}', sessionId: $sessionId);
$stateExport = $exporter->export($graph, $state, $lang);
$recorded = [
    'version' => '1.0',
    'engine_version' => '{{CORE_VERSION}}',
    'graph_code' => $graph->graphCode,
    'flow_id' => $graph->graphId,
    'graph_version' => $graph->graphVersion,
    'dsl_version' => $graph->dslVersion,
    'session' => [
        'session_id' => $sessionId,
        'initial_min_state' => $initial,
        'steps' => $steps,
        'final' => [
            'node_id' => $state->currentNodeId,
            'context' => $state->context->toArray(),
            'timestamp' => $state->updatedAt,
            'is_terminal' => $graph->nodesById[$state->currentNodeId]->isTerminal,
        ],
    ],
];
$debug = new DebugReplayExporter();
echo json_encode([
    'before_confirmation' => $beforeConfirmation,
    'before_confirmation_runtime_availability' => $beforeAvailability,
    'state_export' => $stateExport,
    'trace' => $debug->export($recorded),
    'inspection_window' => $debug->export($recorded, step: 1),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), "\n";
