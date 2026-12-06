<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Application\Api\Replay\GraphCodeResolverInterface;
use ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Replay\ReplayEvidence;
use ExecKernel\Exception\MissingParameterException;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Replay\DebugReplayExporter;
use ExecKernel\Replay\ReplayDivergence;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayRequest;
use ExecKernel\Replay\ReplayResult;

final class ReplayHttpMiddleware
{
    private ReplayHttpResponseFactory $responses;
    private ReplayRequestValidator $validator;
    private DebugReplayExporter $exporter;

    public function __construct(
        private readonly ReplayEngine $replayEngine,
        private readonly ReplaySessionStoreInterface $sessionStore,
        private readonly GraphLoaderInterface $graphLoader,
        ExecKernel $engine,
        private readonly ?GraphCodeResolverInterface $graphCodeResolver = null,
        ?ReplayHttpResponseFactory $responses = null,
        ?ReplayRequestValidator $validator = null,
        ?DebugReplayExporter $exporter = null,
    ) {
        $this->responses = $responses ?? new ReplayHttpResponseFactory($engine, new ErrorHttpMapper());
        $this->validator = $validator ?? new ReplayRequestValidator();
        $this->exporter = $exporter ?? new DebugReplayExporter();
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $traceId = $this->traceId();
        $sessionId = null;

        try {
            $normalized = $this->normalize($request);
            $sessionId = $normalized['session_id'];

            return match ($normalized['action']) {
                'fetch' => $this->handleFetch($normalized['payload'], $traceId),
                'session' => $this->handleReplay($normalized['payload'], 'session', $traceId),
                'partial' => $this->handleReplay($normalized['payload'], 'partial', $traceId),
                'compare' => $this->handleReplay($normalized['payload'], 'compare', $traceId),
                default => $this->responses->error(
                    new MalformedRequestException('Unsupported route.'),
                    $traceId,
                    $sessionId,
                ),
            };
        } catch (\Throwable $exception) {
            return $this->responses->error($exception, $traceId, $sessionId);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function handleFetch(array $payload, string $traceId): HttpResponse
    {
        $request = $this->validator->validateExport($payload);
        $replayPayload = $this->loadDebugReplayTrace($request->sessionId);

        $export = $this->exporter->export(
            $replayPayload,
            $request->step,
            $request->rangeStart,
            $request->rangeEnd,
        );

        if ($export['session']['session_id'] !== $request->sessionId) {
            throw new ReplayMissingSessionDataException('historical_session_mismatch');
        }
        return $this->responses->exportSuccess($export, $traceId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function handleReplay(array $payload, string $action, string $traceId): HttpResponse
    {
        $request = $this->validator->validateExecution($payload, $action, null);
        if ($request->allowSideEffects === true || $request->allowWebhooks === true) {
            throw new ReplayMissingSessionDataException('replay_effects_forbidden');
        }
        $replayPayload = $this->loadReplayPayloadForExecution($request->sessionId, $request->sourceKind);

        // Validate historical identity before calling a target loader.
        if ($request->sourceKind === 'debug_trace') {
            $replayPayload = $this->exporter->export($replayPayload);
            $sourceId = $replayPayload['session']['session_id'];
        } else {
            $replayPayload = ReplayEvidence::copy($replayPayload, 'state_export');
            $sourceId = ReplayEvidence::token($replayPayload['session_id'] ?? null, 'session_id');
            foreach (['graph_code','graph_version','dsl_version','engine_version'] as $field) {
                ReplayEvidence::token($replayPayload[$field] ?? null, $field);
            }
            if (isset($replayPayload['flow_id'])) ReplayEvidence::decimal($replayPayload['flow_id'], 'flow_id');
        }
        if ($sourceId !== $request->sessionId) {
            throw new ReplayMissingSessionDataException('historical_session_mismatch');
        }

        $graph = null;
        if ($request->mode->isStrict()) {
            foreach ([
                'graph_code'=>$request->graphCode, 'flow_id'=>$request->flowId,
                'graph_version'=>$request->graphVersion, 'dsl_version'=>$request->dslVersion,
                'engine_version'=>$request->engineVersion,
            ] as $key=>$requested) {
                if ($requested !== null && $requested !== ($replayPayload[$key] ?? null)) {
                    throw new ReplayMissingSessionDataException('historical_identity_mismatch', ['field'=>$key]);
                }
            }
        } else {
            [$graphCode, $resolvedFlowId] = $this->resolveGraphCode($request->graphCode, $request->flowId, $replayPayload);
            $graph = $this->graphLoader->load($graphCode);
            if ($graph->graphCode !== $graphCode
                || ($resolvedFlowId !== null && $graph->graphId !== null && $graph->graphId !== $resolvedFlowId)
                || ($request->graphVersion !== null && $graph->graphVersion !== $request->graphVersion)
                || ($request->dslVersion !== null && $graph->dslVersion !== $request->dslVersion)) {
                throw new ReplayMissingSessionDataException('target_identity_mismatch');
            }
        }

        $replayRequest = $request->sourceKind === 'debug_trace'
            ? $this->buildReplayRequestFromDebugTrace($replayPayload, $request, $graph)
            : $this->buildReplayRequestFromStateExport($replayPayload, $request, $graph);
        $result = $this->replayEngine->replay($replayRequest);

        $reportId = null;
        if ($action === 'compare') {
            $this->storeComparisonReport($request->sessionId, $result, $graph, $traceId);
            $reportId = $traceId;
        }

        return $this->responses->replaySuccess($result, $request->sessionId, $traceId, $reportId);
    }

    /**
     * @return array{action: string, payload: array<string, mixed>, session_id: ?string}
     */
    private function normalize(HttpRequest $request): array
    {
        $method = strtoupper(trim($request->getMethod()));
        $path = '/' . ltrim($request->getPath(), '/');
        $normalizedPath = rtrim($path, '/');

        if ($normalizedPath === '') {
            $normalizedPath = '/';
        }

        if ($method === 'GET' && str_starts_with($normalizedPath, '/api/replay/')) {
            $sessionId = substr($normalizedPath, strlen('/api/replay/'));
            if ($sessionId === '' || str_contains($sessionId, '/')) {
                throw new MalformedRequestException('session_id is required in the route.', [
                    'path' => $normalizedPath,
                ]);
            }

            $this->assertPathIdentity($sessionId, $request);
            if ($request->getBody() !== []) throw new MalformedRequestException('GET solo admite query params.');
            return [
                'action' => 'fetch',
                'payload' => array_merge($request->getQuery(), ['session_id' => $sessionId]),
                'session_id' => $sessionId,
            ];
        }

        if ($method === 'POST' && str_starts_with($normalizedPath, '/api/replay/session/')) {
            $sessionId = substr($normalizedPath, strlen('/api/replay/session/'));
            if ($sessionId === '' || str_contains($sessionId, '/')) {
                throw new MalformedRequestException('session_id is required in the route.', [
                    'path' => $normalizedPath,
                ]);
            }

            $this->assertPathIdentity($sessionId, $request);
            if ($request->getQuery() !== []) throw new MalformedRequestException('POST solo admite payload.');
            return [
                'action' => 'session',
                'payload' => array_merge($request->getBody(), ['session_id' => $sessionId]),
                'session_id' => $sessionId,
            ];
        }

        if ($method === 'POST' && $request->getQuery() !== []) {
            throw new MalformedRequestException('POST solo admite payload.');
        }

        if ($method === 'POST' && $normalizedPath === '/api/replay/partial') {
            return [
                'action' => 'partial',
                'payload' => $request->getBody(),
                'session_id' => is_string($request->getBody()['session_id'] ?? null) ? $request->getBody()['session_id'] : null,
            ];
        }

        if ($method === 'POST' && $normalizedPath === '/api/replay/compare') {
            return [
                'action' => 'compare',
                'payload' => $request->getBody(),
                'session_id' => is_string($request->getBody()['session_id'] ?? null) ? $request->getBody()['session_id'] : null,
            ];
        }

        throw new MalformedRequestException('Unsupported route or method.', [
            'method' => $method,
            'path' => $normalizedPath,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadReplayPayloadForExecution(string $sessionId, string $sourceKind): array
    {
        return $sourceKind==='debug_trace' ? $this->loadDebugReplayTrace($sessionId) : $this->loadStateExport($sessionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDebugReplayTrace(string $sessionId): array
    {
        $payload = $this->sessionStore->loadDebugReplayTrace($sessionId);
        if ($payload === null) {
            throw new ReplayMissingSessionDataException('debug_replay_not_found', ['session_id' => $sessionId]);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadStateExport(string $sessionId): array
    {
        $payload = $this->sessionStore->loadStateExport($sessionId);
        if ($payload === null) {
            throw new ReplayMissingSessionDataException('state_export_not_found', ['session_id' => $sessionId]);
        }

        return $payload;
    }

    private function assertPathIdentity(string $sessionId, HttpRequest $request): void
    {
        foreach ([$request->getQuery(), $request->getBody()] as $fields) {
            if (array_key_exists('session_id', $fields) && $fields['session_id'] !== $sessionId) {
                throw new MalformedRequestException('session_id contradictorio.');
            }
        }
    }

    /** @return array{string, ?int} */
    private function resolveGraphCode(?string $graphCode, ?int $flowId, array $payload): array
    {
        // Explicit target selectors outrank historical defaults. If both
        // explicit aliases are present, graph_code is canonical.
        if ($graphCode !== null) return [$graphCode, null];
        if ($flowId === null) {
            $sourceCode = ReplayEvidence::token($payload['graph_code'] ?? null, 'graph_code');
            if ($sourceCode !== null) return [$sourceCode, null];
            if (isset($payload['flow_id'])) $flowId = ReplayEvidence::decimal($payload['flow_id'], 'flow_id');
        }
        if ($flowId === null) throw new MissingParameterException('graph_code');
        if ($this->graphCodeResolver === null) {
            throw new MalformedRequestException('No resolver for flow_id.');
        }
        $resolved = ReplayEvidence::token($this->graphCodeResolver->resolveGraphCode($flowId), 'graph_code');
        if ($resolved === null) throw new ReplayMissingSessionDataException('graph_code_missing');
        return [$resolved, $flowId];
    }

    private function buildReplayRequestFromDebugTrace(
        array $payload, ReplayExecutionRequest $input, ?Graph $graph,
    ): ReplayRequest {
        return \ExecKernel\Replay\ReplayScenario::fromTrace($payload,$input->mode,$graph,
            start:$input->startStep,end:$input->endStep,overrides:$input->contextOverrides,
            engineVersion:$input->engineVersion,allowSideEffects:$input->allowSideEffects,allowWebhooks:$input->allowWebhooks);
    }

    private function buildReplayRequestFromStateExport(
        array $payload, ReplayExecutionRequest $input, ?Graph $graph,
    ): ReplayRequest {
        if ($graph===null) throw new ReplayMissingSessionDataException('graph_missing');
        return \ExecKernel\Replay\ReplayScenario::fromStateExport($payload,$graph,
            $input->startStep,$input->endStep,$input->contextOverrides,$input->engineVersion,
            $input->allowSideEffects,$input->allowWebhooks);
    }

    private function storeComparisonReport(string $sessionId, ReplayResult $result, ?Graph $graph, string $reportId): void
    {
        $divergences = array_map(
            static fn (ReplayDivergence $divergence): array => [
                'step_number' => $divergence->stepNumber,
                'type' => $divergence->type,
                'expected' => $divergence->expected,
                'actual' => $divergence->actual,
                'details' => $divergence->details,
            ],
            $result->divergenceReport->divergences,
        );

        $report = [
            'session_id' => $sessionId,
            'report_id' => $reportId,
            'mode' => $result->mode->value,
            'graph_code' => $result->targetGraphCode,
            'flow_id' => $graph?->graphId,
            'final_node_id' => $result->finalNodeId,
            'final_context' => $result->finalContext,
            'divergences' => $divergences,
            'has_divergences' => $result->divergenceReport->hasDivergences(),
            'historical_comparison_complete' => $result->historicalComparisonComplete,
            'stop_reason' => $result->stopReason,
            'attempted_step_count' => $result->attemptedStepCount,
            'completed_step_count' => $result->completedStepCount,
            'time_basis' => $result->timeBasis,
            'evidence_level' => $result->evidenceLevel,
            'terminal_verified' => $result->terminalVerified,
            'final_timestamp' => $result->finalTimestamp,
            'reconstructed_history' => $result->reconstructedHistory,
            'target_graph_code' => $result->targetGraphCode,
            'target_graph_version' => $result->targetGraphVersion,
            'target_dsl_version' => $result->targetDslVersion,
            'target_engine_version' => $result->targetEngineVersion,
        ] + $result->sourceMetadata;

        // An adapter returning void does not prove a write. The unique ID
        // also prevents a stale, otherwise identical report from confirming it.
        try {
            $this->sessionStore->saveComparisonReport($sessionId, $report);
            $readback = $this->sessionStore->loadComparisonReport($sessionId);
        } catch (\Throwable) {
            throw new DependencyFailureException(['reason'=>'comparison_report_write_unconfirmed','report_write_confirmed'=>false]);
        }
        if ($readback !== $report) {
            throw new DependencyFailureException(['reason'=>'comparison_report_write_unconfirmed','report_write_confirmed'=>false]);
        }
    }

    private function traceId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
