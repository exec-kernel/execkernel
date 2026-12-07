<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayMode;
use ExecKernel\Replay\ReplayResult;
use ExecKernel\Replay\ReplayScenario;

$evidence = json_decode(
    file_get_contents(__DIR__ . '/expense-evidence.json'),
    true, 512, JSON_THROW_ON_ERROR,
);
$trace = $evidence['trace'];
$loader = new JsonGraphLoader();
$historicalGraph = $loader->load(__DIR__ . '/evidence-expense-graph.json');

// The target is a separate definition. The source trace stays unchanged.
$targetDefinition = json_decode(
    file_get_contents(__DIR__ . '/evidence-expense-graph.json'),
    true, 512, JSON_THROW_ON_ERROR,
);
$targetDefinition['graph_version'] = '1.1.0';
$targetDefinition['conditions'][0]['params']['value'] = 100;
$targetGraph = $loader->load(json_encode($targetDefinition, JSON_THROW_ON_ERROR));

$dispatcher = new FlowEventsDispatcher();
$evaluator = new ConditionEvaluator(
    [], $dispatcher, FixedTimeProvider::fromTimestamp(1700000000),
    dateTimeEvaluator: new DateTimeEvaluator('UTC'),
    sessionTtlSeconds: null,
);
$navigator = new Navigator($evaluator, new CycleBreaker($dispatcher), $dispatcher);
$replay = new ReplayEngine($navigator, engineVersion: '{{CORE_VERSION}}');

$strict = $replay->replay(ReplayScenario::fromTrace(
    $trace, ReplayMode::STRICT, historicalGraph: $historicalGraph,
));
$unchanged = $replay->replay(ReplayScenario::fromTrace(
    $trace, ReplayMode::REEVALUATION,
    target: $historicalGraph, historicalGraph: $historicalGraph,
    engineVersion: '{{CORE_VERSION}}', allowSideEffects: false, allowWebhooks: false,
));
$changed = $replay->replay(ReplayScenario::fromTrace(
    $trace, ReplayMode::REEVALUATION,
    target: $targetGraph, historicalGraph: $historicalGraph,
    engineVersion: '{{CORE_VERSION}}', allowSideEffects: false, allowWebhooks: false,
));
$partialRequest = ReplayScenario::fromTrace(
    $trace, ReplayMode::REEVALUATION,
    target: $targetGraph, historicalGraph: $historicalGraph,
    start: 1, end: 1,
    engineVersion: '{{CORE_VERSION}}', allowSideEffects: false, allowWebhooks: false,
);
$partial = $replay->replay($partialRequest);

function report(ReplayResult $result): array
{
    return [
        'mode' => $result->mode->value,
        'final_node' => $result->finalNodeId,
        'final_context' => $result->finalContext,
        'evidence_level' => $result->evidenceLevel,
        'terminal_verified' => $result->terminalVerified,
        'reconstructed_history' => $result->reconstructedHistory,
        'time_basis' => $result->timeBasis,
        'attempted_steps' => $result->attemptedStepCount,
        'completed_steps' => $result->completedStepCount,
        'historical_comparison_complete' => $result->historicalComparisonComplete,
        'stop_reason' => $result->stopReason,
        'source_metadata' => $result->sourceMetadata,
        'divergences' => array_map(static fn ($d): array => [
            'step' => $d->stepNumber,
            'type' => $d->type,
            'expected' => $d->expected,
            'actual' => $d->actual,
            'details' => $d->details,
        ], $result->divergenceReport->divergences),
    ];
}

echo json_encode([
    'strict' => report($strict),
    'unchanged_target' => report($unchanged),
    'changed_target' => report($changed),
    'partial_initial' => [
        'node' => $partialRequest->initialNodeId,
        'context' => $partialRequest->initialContext,
        'history' => $partialRequest->initialHistory,
        'created_at' => $partialRequest->createdAt,
        'initial_timestamp' => $partialRequest->initialTimestamp,
        'first_step_number' => $partialRequest->firstStepNumber,
    ],
    'partial_changed_target' => report($partial),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), "\n";
