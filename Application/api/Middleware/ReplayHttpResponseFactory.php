<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ErrorCatalog;
use ExecKernel\Replay\ReplayDivergence;
use ExecKernel\Replay\ReplayResult;
use ExecKernel\Replay\ReplayStep;

final class ReplayHttpResponseFactory
{
    public function __construct(
        ExecKernel $engine, // Retain constructor compatibility; replay errors must not dispatch live events.
        private readonly ErrorHttpMapper $mapper = new ErrorHttpMapper(),
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function exportSuccess(array $payload, string $traceId): HttpResponse
    {
        return new HttpResponse(200, [
            'trace_id' => $traceId,
            'replay' => $payload,
        ]);
    }

    public function replaySuccess(ReplayResult $result, string $sessionId, string $traceId, ?string $reportId = null): HttpResponse
    {
        $divergences = array_map(
            fn (ReplayDivergence $divergence): array => [
                'step_number' => $divergence->stepNumber,
                'type' => $divergence->type,
                'expected' => $divergence->expected,
                'actual' => $divergence->actual,
                'details' => $divergence->details,
            ],
            $result->divergenceReport->divergences,
        );

        $steps = array_map(
            fn (ReplayStep $step): array => [
                'step_number' => $step->stepNumber,
                'node_before' => $step->nodeBefore,
                'node_after' => $step->nodeAfter,
                'selected_edge' => $step->selectedEdge,
                'available_edges' => $step->availableEdges,
                'context_diff' => $step->contextDiff,
                'timestamp' => $step->timestamp,
                'evaluated_conditions' => $step->evaluatedConditions,
            ],
            $result->steps,
        );

        return new HttpResponse(200, [
            'trace_id' => $traceId,
            'session_id' => $sessionId,
            'mode' => $result->mode->value,
            'final_node_id' => $result->finalNodeId,
            'final_context' => $result->finalContext,
            'steps' => $steps,
            'divergences' => $divergences,
            'has_divergences' => $result->divergenceReport->hasDivergences(),
        ] + ($result->evidenceLevel === null ? [] : [
            'evidence_level' => $result->evidenceLevel,
            'terminal_verified' => $result->terminalVerified,
            'final_timestamp' => $result->finalTimestamp,
            'reconstructed_history' => $result->reconstructedHistory,
        ]) + ($result->targetGraphCode === null ? [] : [
            'target_graph_code' => $result->targetGraphCode,
            'target_graph_version' => $result->targetGraphVersion,
            'target_dsl_version' => $result->targetDslVersion,
            'target_engine_version' => $result->targetEngineVersion,
            'attempted_step_count' => $result->attemptedStepCount,
            'time_basis' => $result->timeBasis,
            'historical_comparison_complete' => $result->historicalComparisonComplete,
            'completed_step_count' => $result->completedStepCount,
            'stop_reason' => $result->stopReason,
        ]) + ($reportId === null ? [] : [
            'report_id' => $reportId,
            'report_write_confirmed' => true,
        ]) + $result->sourceMetadata);
    }

    public function error(\Throwable $exception, string $traceId, ?string $sessionId = null, ?int $timestamp = null): HttpResponse
    {
        $status = $this->mapper->resolveStatus($exception);
        // Do not send replay errors through the live engine's observers,
        // clock, logs, audit or event bridge. Public errors are catalog-only.
        $catalog = ErrorCatalog::get();
        $code = $exception instanceof ExecKernelException ? $exception->ekCode : 'EK-SYS-001';
        if (!isset($catalog[$code])) $code = 'EK-SYS-001';
        $definition = $catalog[$code];
        $error = [
            'ek_code'=>$code,
            'message'=>$status >= 500 ? 'Error interno de ExecKernel.' : $definition['message'],
            'severity'=>$status >= 500 ? 'FATAL' : $definition['severity'],
            'context'=>[],
            'hint'=>null,
            'http'=>$status,
            'trace_id'=>$traceId,
        ];
        if ($timestamp !== null) $error['timestamp'] = $timestamp;
        if ($exception instanceof \ExecKernel\Exception\DependencyFailureException
            && ($exception->context['report_write_confirmed'] ?? null) === false) {
            $error['context']['report_write_confirmed'] = false;
        }
        $payload = ['error'=>$error,'trace_id'=>$traceId];

        if ($exception instanceof ExecKernelException) {
            $payload['session_id'] = $sessionId !== null && trim($sessionId) !== ''
                && preg_match('//u', $sessionId) === 1 && preg_match('/[\x00-\x1f\x7f]/', $sessionId) !== 1
                ? $sessionId : null;
        }

        return new HttpResponse($status, $payload);
    }
}
