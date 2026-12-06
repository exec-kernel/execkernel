<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ReplayIncompatibleEngineVersionException;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Exception\ReplayNonDeterministicRuleException;
use ExecKernel\Domain\Engine\Rules\RuleParameterContract;

final class ReplayEngine
{
    public function __construct(
        private readonly Navigator $navigator,
        private readonly string $engineVersion = '1.0.0',
    ) {
    }

    public function replay(ReplayRequest $request): ReplayResult
    {
        if ($request->mode->isStrict()) {
            return $this->runStrictReplay($request);
        }

        return $this->runReevaluationReplay($request);
    }

    private function runStrictReplay(ReplayRequest $request): ReplayResult
    {
        $historical = ReplayEvidence::reconstruct($request);

        return new ReplayResult(
            mode: $request->mode,
            finalNodeId: $historical['node'],
            finalContext: $historical['context'],
            steps: $request->steps,
            divergenceReport: new ReplayDivergenceReport(),
            evidenceLevel: $request->graph === null ? 'trace_consistency' : 'graph_consistency',
            terminalVerified: $historical['terminal'],
            finalTimestamp: $historical['timestamp'],
            recordedFinal: $request->recordedFinal,
            reconstructedHistory: $historical['history'],
            sourceMetadata: $request->sourceMetadata,
        );
    }

    private function runReevaluationReplay(ReplayRequest $request): ReplayResult
    {
        $graph = $request->graph;
        if (!$graph instanceof Graph) {
            throw new ReplayMissingSessionDataException('graph_missing');
        }

        $this->assertEngineCompatibility($request);
        $this->assertGraphConsistency($request, $graph);

        $this->assertReevaluationInputs($request, $graph);
        // Each invocation owns its rules, transient state and null sinks.
        $navigator = $this->navigator->cloneForReplay();
        $state = $this->buildInitialState($request, $graph, $navigator);
        $divergences = [];
        $attemptedStepCount = 0;
        $completedStepCount = 0;
        $stopReason = null;
        $complete = ($request->sourceMetadata['source_kind'] ?? null) === 'debug_trace';

        foreach ($request->steps as $step) {
            $edge = $graph->edgesById[$step->selectedEdge] ?? null;
            if ($edge === null || $edge->fromNode !== $state->currentNodeId
                || $graph->nodesById[$state->currentNodeId]->isTerminal) {
                $stopReason = $edge === null ? 'edge_missing'
                    : ($edge->fromNode !== $state->currentNodeId ? 'edge_source_mismatch' : 'terminal_before_step');
                $divergences[] = new ReplayDivergence($step->stepNumber,$stopReason,
                    ['edge_id'=>$step->selectedEdge,'node_before'=>$step->nodeBefore,'node_after'=>$step->nodeAfter],
                    $edge === null ? null : ['edge_id'=>$edge->id,'node_before'=>$edge->fromNode,'node_after'=>$edge->toNode]);
                break;
            }
            $contextUpdates = $step->contextDiff !== [] ? new Context($step->contextDiff, $navigator->securityPolicy()->contextPolicy()) : null;
            $timestamp = $step->timestamp ?? $request->fixedEvaluationTimestamp;
            ++$attemptedStepCount;
            try {
                $state = $navigator->navigate($graph,$state,$step->selectedEdge,$contextUpdates,null,$timestamp);
            } catch (ExecKernelException $exception) {
                // Expected logical denials are comparison results. Malformed
                // target rules, invalid input, serialization and infrastructure
                // failures must not become successful comparison reports.
                if (!$exception instanceof \ExecKernel\Exception\ForbiddenEdgeException
                    && !$exception instanceof \ExecKernel\Exception\ForbiddenEdgePolicyException
                    && !$exception instanceof \ExecKernel\Exception\CycleBreakerViolationException
                    && !$exception instanceof \ExecKernel\Exception\SessionExpiredException
                    && !$exception instanceof \ExecKernel\Exception\TransitionRateLimitExceededException
                    && !$exception instanceof \ExecKernel\Exception\MaxDepthExceededException
                    && !$exception instanceof \ExecKernel\Exception\SessionStateSizeExceededException) throw $exception;
                $stopReason = 'edge_blocked';
                $divergences[] = new ReplayDivergence($step->stepNumber,'edge_blocked',$step->nodeAfter,$exception->ekCode,
                    ['edge_id'=>$step->selectedEdge,'context'=>$exception->context]);
                if ($exception instanceof \ExecKernel\Exception\ForbiddenEdgeException) {
                    array_push($divergences,...$this->compareEvaluatedConditions($step,$navigator->lastConditionEvaluationTrace()));
                }
                break;
            }
            ++$completedStepCount;
            if ($step->evaluatedConditions === null) $complete = false;
            array_push($divergences,...$this->compareEvaluatedConditions($step,$navigator->lastConditionEvaluationTrace()));

            if ($state->currentNodeId !== $step->nodeAfter) {
                $stopReason = 'node_after_mismatch';
                $divergences[] = new ReplayDivergence($step->stepNumber,'node_after_mismatch',$step->nodeAfter,$state->currentNodeId,
                    ['edge_id'=>$step->selectedEdge]);
                break;
            }
        }
        // Compare a recorded boundary only when the planned range was
        // completed. A blocked/remapped run already reports its actual stop.
        $complete = $complete && $stopReason === null && $completedStepCount === count($request->steps);
        if ($complete && $request->recordedFinal !== null) {
            $last = $request->steps === [] ? $request->firstStepNumber : $request->steps[array_key_last($request->steps)]->stepNumber;
            if (array_key_exists('context',$request->recordedFinal) && $request->recordedFinal['context'] !== $state->context->all())
                $divergences[] = new ReplayDivergence($last,'final_context_mismatch',$request->recordedFinal['context'],$state->context->all());
            if (array_key_exists('is_terminal',$request->recordedFinal) && $request->recordedFinal['is_terminal'] !== $graph->nodesById[$state->currentNodeId]->isTerminal)
                $divergences[] = new ReplayDivergence($last,'terminal_mismatch',$request->recordedFinal['is_terminal'],$graph->nodesById[$state->currentNodeId]->isTerminal);
        }

        return new ReplayResult(
            mode: $request->mode,
            finalNodeId: $state->currentNodeId,
            finalContext: $state->context->all(),
            steps: $request->steps,
            divergenceReport: new ReplayDivergenceReport($divergences),
            evidenceLevel: 'counterfactual',
            terminalVerified: $graph->nodesById[$state->currentNodeId]->isTerminal,
            finalTimestamp: $state->updatedAt,
            reconstructedHistory: ['nodes' => $state->history->nodes(), 'edges' => $state->history->edges()],
            targetGraphCode: $graph->graphCode,
            targetGraphVersion: $graph->graphVersion,
            targetDslVersion: $graph->dslVersion,
            targetEngineVersion: $this->engineVersion,
            attemptedStepCount: $attemptedStepCount,
            timeBasis: $request->fixedEvaluationTimestamp === null ? 'explicit_steps' : 'fixed_scenario',
            sourceMetadata: $request->sourceMetadata,
            historicalComparisonComplete: $complete,
            stopReason: $stopReason,
            completedStepCount: $completedStepCount,
        );
    }

    private function assertEngineCompatibility(ReplayRequest $request): void
    {
        if ($request->engineVersion !== null && $request->engineVersion !== $this->engineVersion) {
            throw new ReplayIncompatibleEngineVersionException($request->engineVersion, $this->engineVersion);
        }
    }

    private function assertGraphConsistency(ReplayRequest $request, Graph $graph): void
    {
        if ($request->graphCode !== null && $request->graphCode !== $graph->graphCode) {
            throw new ReplayMissingSessionDataException('graph_code_mismatch', [
                'expected' => $request->graphCode,
                'actual' => $graph->graphCode,
            ]);
        }

        if ($request->graphCode !== null) {
            return;
        }

        if ($request->flowId !== null && $graph->graphId !== null && $request->flowId !== $graph->graphId) {
            throw new ReplayMissingSessionDataException('flow_id_mismatch', [
                'expected' => $request->flowId,
                'actual' => $graph->graphId,
            ]);
        }
    }

    /** Validate the selected path before constructing any runtime state. */
    private function assertReevaluationInputs(ReplayRequest $request, Graph $graph): void
    {
        if ($request->allowSideEffects === true || $request->allowWebhooks === true) {
            ReplayEvidence::reject('replay_effects_forbidden');
        }
        if (($request->graphVersion !== null && $request->graphVersion !== $graph->graphVersion)
            || ($request->dslVersion !== null && $request->dslVersion !== $graph->dslVersion)) {
            ReplayEvidence::reject('target_revision_mismatch');
        }
        if (!isset($graph->nodesById[$request->initialNodeId]) || $request->firstStepNumber < 0) {
            ReplayEvidence::reject('initial_node_or_step_invalid');
        }
        $timestamp = $request->initialTimestamp;
        $node = $request->initialNodeId;
        foreach ($request->steps as $index => $step) {
            if ($index > PHP_INT_MAX - $request->firstStepNumber
                || $step->stepNumber !== $request->firstStepNumber + $index) {
                ReplayEvidence::reject('step_number_invalid', ['step' => $step->stepNumber]);
            }
            $time = $step->timestamp ?? $request->fixedEvaluationTimestamp;
            if ($time === null || $time < $timestamp
                || ($request->fixedEvaluationTimestamp !== null && $time !== $request->fixedEvaluationTimestamp)) {
                ReplayEvidence::reject('step_timestamp_invalid', ['step' => $step->stepNumber]);
            }
            if ($step->nodeBefore !== $node) {
                ReplayEvidence::reject('node_before_mismatch', ['step' => $step->stepNumber]);
            }
            if ($step->selectedEdge === null) {
                ReplayEvidence::reject('selected_edge_missing', ['step' => $step->stepNumber]);
            }
            if ($step->availableEdges !== null) {
                if (!array_is_list($step->availableEdges) || !in_array($step->selectedEdge,$step->availableEdges,true))
                    ReplayEvidence::reject('selected_edge_not_available',['step'=>$step->stepNumber]);
                $seen=[];
                foreach ($step->availableEdges as $id) {
                    if (!is_int($id)||isset($seen[$id])) ReplayEvidence::reject('available_edges_invalid',['step'=>$step->stepNumber]);
                    $seen[$id]=true;
                }
            }
            if ($step->evaluatedConditions !== null)
                $this->normalizeEvaluatedConditions($step,$step->evaluatedConditions,'expected');
            // Reject executable extensions on the entire selected sequence,
            // even when an earlier transition would block.
            foreach ($graph->conditionsByEdge[$step->selectedEdge] ?? [] as $condition) {
                if ($condition->rule === 'custom_rule' || !in_array($condition->rule, RuleParameterContract::TYPES, true)) {
                    throw new ReplayNonDeterministicRuleException($condition->rule);
                }
            }
            $timestamp = $time;
            $node = $step->nodeAfter;
        }
    }

    private function buildInitialState(ReplayRequest $request, Graph $graph, Navigator $navigator): SessionState
    {
        $context = new Context($request->initialContext, $navigator->securityPolicy()->contextPolicy());
        $timestamp = $request->initialTimestamp;
        $history = $request->initialHistory;
        if ($history === null) {
            if ($request->initialNodeId !== $graph->rootNodeId || $request->firstStepNumber !== 0
                || $request->createdAt !== null || $request->lastTransitionAt !== null) {
                ReplayEvidence::reject('initial_history_missing');
            }
            $history = ['nodes' => [$request->initialNodeId], 'edges' => []];
            $createdAt = $lastTransitionAt = $timestamp;
        } else {
            $nodes = $history['nodes'] ?? null;
            $edges = $history['edges'] ?? null;
            if (!is_array($nodes) || !array_is_list($nodes)
                || !is_array($edges) || !array_is_list($edges)
                || count($nodes) !== count($edges) + 1 || count($edges) !== $request->firstStepNumber
                || ($nodes[0] ?? null) !== $graph->rootNodeId
                || $nodes[array_key_last($nodes)] !== $request->initialNodeId
                || $request->createdAt === null || $request->lastTransitionAt === null
                || $request->createdAt > $request->lastTransitionAt || $request->lastTransitionAt > $timestamp) {
                ReplayEvidence::reject('initial_history_invalid');
            }
            $seen = [];
            foreach ($nodes as $node) {
                if (!is_int($node) || !isset($graph->nodesById[$node])) ReplayEvidence::reject('initial_history_invalid');
            }
            foreach ($edges as $index => $edgeId) {
                if (!is_int($edgeId) || isset($seen[$edgeId])) ReplayEvidence::reject('initial_history_invalid');
                $seen[$edgeId] = true;
                $edge = $graph->edgesById[$edgeId] ?? null;
                if ($edge === null || $edge->fromNode !== $nodes[$index] || $edge->toNode !== $nodes[$index + 1]
                    || $graph->nodesById[$nodes[$index]]->isTerminal) {
                    ReplayEvidence::reject('initial_history_invalid');
                }
            }
            $createdAt = $request->createdAt;
            $lastTransitionAt = $request->lastTransitionAt;
        }

        $state = new SessionState(
            $graph->graphCode,
            $request->initialNodeId,
            $context,
            new History($history['edges'], $history['nodes']),
            $createdAt,
            $timestamp,
            $lastTransitionAt,
            $graph->graphVersion,
            $graph->dslVersion,
            $graph->graphId,
        );
        $navigator->securityPolicy()->assertSessionStateSize($state);
        return $state;
    }

    /**
     * Compare the selected edge's ordered rule occurrences. No outcome is
     * invented for alternative edges that this replay did not evaluate.
     */
    private function compareEvaluatedConditions(ReplayStep $step,array $actualConditions):array
    {
        if ($step->evaluatedConditions === null) return [];
        $expected = $this->normalizeEvaluatedConditions($step,$step->evaluatedConditions,'expected');
        $actual = $this->normalizeEvaluatedConditions($step,$actualConditions,'actual');
        $divergences=[];
        $expectedOrder=array_keys($expected);
        $actualOrder=array_keys($actual);
        $commonExpected=array_values(array_intersect($expectedOrder,$actualOrder));
        $commonActual=array_values(array_intersect($actualOrder,$expectedOrder));
        if ($commonExpected!==$commonActual)
            $divergences[]=new ReplayDivergence($step->stepNumber,'rule_order_mismatch',$commonExpected,$commonActual,
                ['edge_id'=>$step->selectedEdge]);
        foreach ($expected as $key=>$row) {
            $other=$actual[$key]??null;
            $details=['edge_id'=>$step->selectedEdge,'rule'=>$row['rule'],'occurrence'=>$row['occurrence']];
            if ($other===null) {
                $divergences[]=new ReplayDivergence($step->stepNumber,'rule_missing',$row,null,$details);
                continue;
            }
            $matches=$row['result']===$other['result'];
            // Missing details are unknown, not evidence of an empty runtime
            // result. If provided, compare exact types and order excluding
            // only the measured environmental duration.
            $detailMatches=!array_key_exists('details',$row) || (array_key_exists('details',$other)&&$row['details']===$other['details']);
            if (!$matches||!$detailMatches)
                $divergences[]=new ReplayDivergence($step->stepNumber,'rule_outcome_mismatch',$row,$other,
                    $details+['comparison'=>$matches?'details_mismatch':'result_mismatch']);
        }
        foreach ($actual as $key=>$row) if (!isset($expected[$key]))
            $divergences[]=new ReplayDivergence($step->stepNumber,'rule_unexpected',null,$row,
                ['edge_id'=>$step->selectedEdge,'rule'=>$row['rule'],'occurrence'=>$row['occurrence']]);
        return $divergences;
    }

    private function normalizeEvaluatedConditions(ReplayStep $step,array $conditions,string $source):array
    {
        if (!array_is_list($conditions)) ReplayEvidence::reject('evaluated_conditions_invalid',['step'=>$step->stepNumber,'source'=>$source]);
        $rows=[];$counts=[];
        foreach ($conditions as $row) {
            if (!is_array($row)||!is_int($row['edge_id']??null)||!is_string($row['rule']??null)
                ||preg_match('/^[a-z0-9_]+$/D',$row['rule'])!==1||!is_bool($row['result']??null)
                ||(array_key_exists('details',$row)&&!is_array($row['details'])))
                ReplayEvidence::reject('evaluated_conditions_invalid',['step'=>$step->stepNumber,'source'=>$source]);
            if ($row['edge_id']!==$step->selectedEdge) continue;
            $rule=$row['rule'];$occurrence=$counts[$rule]??0;$counts[$rule]=$occurrence+1;
            $normalized=['edge_id'=>$row['edge_id'],'rule'=>$rule,'occurrence'=>$occurrence,'result'=>$row['result']];
            if (array_key_exists('details',$row)) {
                $details=$row['details'];unset($details['duration_ms']);$normalized['details']=$details;
            }
            $rows[$rule.':'.$occurrence]=$normalized;
        }
        return $rows;
    }
}
