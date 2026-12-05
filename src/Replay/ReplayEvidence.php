<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\DeclarativeArray;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Exception\SerializationException;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

/** @internal Exact historical evidence; never invokes a runtime evaluator. */
final class ReplayEvidence
{
    public static function reject(string $reason, array $details = []): never
    {
        throw new ReplayMissingSessionDataException($reason, $details);
    }

    public static function copy(array $value, string $field): array
    {
        try {
            $copy = DeclarativeArray::snapshot($value);
            (new SessionStatePersistenceSerializer())->encode($copy);
            return $copy;
        } catch (GraphValidationException|SerializationException) {
            self::reject('non_declarative_evidence', ['field' => $field]);
        }
    }

    public static function map(array $value, string $field): array
    {
        foreach ($value as $key => $_) {
            if (!is_string($key)) {
                self::reject('evidence_map_invalid', ['field' => $field]);
            }
        }
        return self::copy($value, $field);
    }

    public static function value(mixed $value, string $field): mixed
    {
        return self::copy(['value' => $value], $field)['value'];
    }

    /** @return ReplayStep[] */
    public static function steps(array $steps): array
    {
        if (!array_is_list($steps)) {
            self::reject('steps_invalid');
        }
        $copy = [];
        foreach ($steps as $step) {
            if (!$step instanceof ReplayStep) {
                self::reject('step_invalid');
            }
            $copy[] = $step;
        }
        return $copy;
    }

    public static function integer(mixed $value, string $field): int
    {
        if (!is_int($value)) {
            self::reject('evidence_integer_invalid', ['field' => $field]);
        }
        return $value;
    }

    /** Bounded legacy decimal aliases, not arbitrary numeric coercion. */
    public static function decimal(mixed $value, string $field): int
    {
        if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        return self::integer($value, $field);
    }

    public static function token(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            self::reject('evidence_identity_invalid', ['field' => $field]);
        }
        return $value;
    }

    public static function timestamp(mixed $value, string $field): int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1)) {
            return self::decimal($value, $field);
        }
        // The evidence clock is epoch seconds. Do not round fractions,
        // infer a timezone, accept a relative date, or consult wall time.
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            self::reject('timestamp_invalid', ['field' => $field]);
        }
        $absolute = (new DateTimeEvaluator('UTC'))->toDateTime($value);
        if ($absolute === null) {
            self::reject('timestamp_invalid', ['field' => $field]);
        }
        return $absolute->getTimestamp();
    }

    public static function stepFromArray(array $row): ReplayStep
    {
        foreach (['context_diff', 'available_edges', 'evaluated_conditions'] as $field) {
            if (!array_key_exists($field, $row) || !is_array($row[$field])) {
                self::reject('step_evidence_missing', ['field' => $field]);
            }
        }
        return new ReplayStep(
            self::integer($row['step_number'] ?? null, 'step_number'),
            self::integer($row['node_before'] ?? null, 'node_before'),
            self::integer($row['node_after'] ?? null, 'node_after'),
            self::integer($row['selected_edge'] ?? null, 'selected_edge'),
            $row['available_edges'],
            $row['context_diff'],
            self::timestamp($row['timestamp'] ?? null, 'steps.timestamp'),
            $row['evaluated_conditions'],
            self::token($row['edge_block_reason'] ?? null, 'edge_block_reason'),
        );
    }

    /** @return array{node:int,context:array,timestamp:int,history:array,terminal:?bool} */
    public static function reconstruct(ReplayRequest $request): array
    {
        $graph = $request->graph;
        $node = $request->initialNodeId;
        $context = $request->initialContext;
        $timestamp = $request->initialTimestamp;
        $history = $request->initialHistory ?? ['nodes' => [$node], 'edges' => []];
        if ($request->initialHistory !== null) {
            $nodes=$history['nodes']??null;$edges=$history['edges']??null;
            if (!is_array($nodes)||!array_is_list($nodes)||!is_array($edges)||!array_is_list($edges)
                ||count($nodes)!==count($edges)+1||count($edges)!==$request->firstStepNumber
                ||$nodes[array_key_last($nodes)]!==$node) self::reject('initial_history_invalid');
            foreach ([$nodes,$edges] as $list) foreach ($list as $id) self::integer($id,'history_id');
            if ($graph!==null) {
                foreach ($edges as $index=>$id) {
                    $edge=$graph->edgesById[$id]??null;
                    if ($edge===null||$edge->fromNode!==$nodes[$index]||$edge->toNode!==$nodes[$index+1])
                        self::reject('initial_history_invalid');
                }
            }
        }
        if ($request->firstStepNumber < 0) {
            self::reject('step_number_invalid');
        }
        if ($graph !== null) {
            if (($request->graphCode !== null && $request->graphCode !== $graph->graphCode)
                || ($request->flowId !== null && $graph->graphId !== null && $request->flowId !== $graph->graphId)
                || ($request->graphVersion !== null && $request->graphVersion !== $graph->graphVersion)
                || ($request->dslVersion !== null && $request->dslVersion !== $graph->dslVersion)) {
                self::reject('historical_graph_mismatch');
            }
            if (!isset($graph->nodesById[$node])) {
                self::reject('initial_node_missing');
            }
        }

        foreach ($request->steps as $index => $step) {
            if ($index > PHP_INT_MAX - $request->firstStepNumber
                || $step->stepNumber !== $request->firstStepNumber + $index) {
                self::reject('step_number_invalid', ['step' => $step->stepNumber]);
            }
            if ($step->timestamp === null || $step->timestamp < $timestamp) {
                self::reject('step_timestamp_invalid', ['step' => $step->stepNumber]);
            }
            if ($step->nodeBefore !== $node) {
                self::reject('node_before_mismatch', ['step' => $step->stepNumber]);
            }
            if ($step->selectedEdge === null || $step->edgeBlockReason !== null) {
                self::reject('selected_edge_missing_or_blocked', ['step' => $step->stepNumber]);
            }
            if ($step->availableEdges === null || !array_is_list($step->availableEdges)) {
                self::reject('available_edges_invalid', ['step' => $step->stepNumber]);
            }
            $available = [];
            foreach ($step->availableEdges as $edgeId) {
                if (!is_int($edgeId) || isset($available[$edgeId])) {
                    self::reject('available_edges_invalid', ['step' => $step->stepNumber]);
                }
                $available[$edgeId] = true;
                if ($graph !== null && (($graph->edgesById[$edgeId] ?? null)?->fromNode !== $node)) {
                    self::reject('available_edge_origin_mismatch', ['step' => $step->stepNumber]);
                }
            }
            if (!isset($available[$step->selectedEdge])) {
                self::reject('selected_edge_not_available', ['step' => $step->stepNumber]);
            }
            if ($graph !== null) {
                $edge = $graph->edgesById[$step->selectedEdge] ?? null;
                if ($edge === null || $edge->fromNode !== $node || $edge->toNode !== $step->nodeAfter
                    || !isset($graph->nodesById[$step->nodeAfter]) || $graph->nodesById[$node]->isTerminal) {
                    self::reject('historical_edge_mismatch', ['step' => $step->stepNumber]);
                }
            }
            self::assertOutcomes($step, $graph, $available);
            $context = array_replace($context, $step->contextDiff);
            $node = $step->nodeAfter;
            $timestamp = $step->timestamp;
            $history['nodes'][] = $node;
            $history['edges'][] = $step->selectedEdge;
        }

        $terminal = $graph === null ? null : $graph->nodesById[$node]->isTerminal;
        if ($terminal !== null && $request->expectedTerminal !== null && $terminal !== $request->expectedTerminal) {
            self::reject($request->expectedTerminal ? 'final_node_not_terminal' : 'final_node_unexpected_terminal');
        }
        $final = $request->recordedFinal;
        if ($final !== null) {
            if (($final['node_id'] ?? null) !== $node
                || (array_key_exists('context', $final) && $final['context'] !== $context)
                || (array_key_exists('timestamp', $final) && $final['timestamp'] !== $timestamp)
                || (array_key_exists('is_terminal', $final) && (!is_bool($final['is_terminal'])
                    || ($terminal !== null && $final['is_terminal'] !== $terminal)
                    || ($request->expectedTerminal !== null && $final['is_terminal'] !== $request->expectedTerminal)))
                || (array_key_exists('outputs', $final) && (!is_array($final['outputs']) || !array_is_list($final['outputs'])))) {
                self::reject('recorded_final_mismatch');
            }
            foreach ($final['outputs'] ?? [] as $output) {
                if (!is_array($output) || !is_string($output['type'] ?? null) || $output['type'] === '') {
                    self::reject('recorded_output_invalid');
                }
            }
        }
        return ['node' => $node, 'context' => $context, 'timestamp' => $timestamp, 'history' => $history, 'terminal' => $terminal];
    }

    private static function assertOutcomes(ReplayStep $step, ?Graph $graph, array $available): void
    {
        if ($step->evaluatedConditions === null || !array_is_list($step->evaluatedConditions)) {
            self::reject('evaluated_conditions_incomplete', ['step' => $step->stepNumber]);
        }
        $byEdge = [];
        $blocked = [];
        foreach ($step->evaluatedConditions as $outcome) {
            if (!is_array($outcome) || !is_int($outcome['edge_id'] ?? null)
                || !is_string($outcome['rule'] ?? null)
                || preg_match('/^[a-z0-9_]+$/D', $outcome['rule']) !== 1
                || !is_bool($outcome['result'] ?? null)
                || (array_key_exists('details', $outcome) && !is_array($outcome['details']))) {
                self::reject('evaluated_conditions_invalid', ['step' => $step->stepNumber]);
            }
            $edge = $outcome['edge_id'];
            if (($graph !== null && (($graph->edgesById[$edge] ?? null)?->fromNode !== $step->nodeBefore))
                || isset($blocked[$edge]) || (!$outcome['result'] && isset($available[$edge]))) {
                self::reject('evaluated_conditions_invalid', ['step' => $step->stepNumber]);
            }
            $byEdge[$edge][] = $outcome['rule'];
            if (!$outcome['result']) {
                $blocked[$edge] = true;
            }
        }
        if ($graph === null) {
            return;
        }
        // The recorded sequence identifies each occurrence, even when
        // several rules share the same canonical type. Selected edge
        // must be fully successful; other recorded edges may short-circuit.
        $byEdge[$step->selectedEdge] ??= [];
        foreach ($byEdge as $edge => $actual) {
            $expected = array_values(array_map(static fn ($c): string => $c->rule, $graph->conditionsByEdge[$edge] ?? []));
            if (array_slice($expected, 0, count($actual)) !== $actual) {
                self::reject('evaluated_conditions_invalid', ['step' => $step->stepNumber, 'edge_id' => $edge]);
            }
            if (!isset($blocked[$edge]) && $actual !== $expected) {
                self::reject('evaluated_conditions_incomplete', ['step' => $step->stepNumber, 'edge_id' => $edge]);
            }
        }
    }
}
