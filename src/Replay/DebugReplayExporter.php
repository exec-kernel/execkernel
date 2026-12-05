<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

final class DebugReplayExporter
{
    public function export(array $payload, ?int $step = null, ?int $rangeStart = null, ?int $rangeEnd = null): array
    {
        $payload = ReplayEvidence::copy($payload, 'debug_replay');
        if (array_key_exists('version', $payload) && $payload['version'] !== '1.0') {
            ReplayEvidence::reject('unsupported_replay_format');
        }
        if ((array_key_exists('export_scope', $payload) && $payload['export_scope'] !== 'full_trace')
            || array_key_exists('window', $payload)) {
            ReplayEvidence::reject('inspection_window_not_full_trace');
        }
        $session = $payload['session'] ?? null;
        if (!is_array($session) || !is_array($session['initial_min_state'] ?? null)
            || !is_array($session['steps'] ?? null) || !array_is_list($session['steps'])) {
            ReplayEvidence::reject('debug_trace_missing');
        }
        $identity = [];
        foreach (['graph_code', 'flow_id', 'graph_version', 'dsl_version', 'engine_version', 'session_id'] as $key) {
            $normalize = static fn ($v) => $v === null ? null : ($key === 'flow_id'
                ? ReplayEvidence::decimal($v, $key) : ReplayEvidence::token($v, $key));
            $hasRoot = array_key_exists($key, $payload);
            $hasSession = array_key_exists($key, $session);
            $root = $normalize($payload[$key] ?? null);
            $inner = $normalize($session[$key] ?? null);
            if ($hasRoot && $hasSession && $root !== $inner) {
                ReplayEvidence::reject('debug_identity_conflict', ['field' => $key]);
            }
            $identity[$key] = $hasRoot ? $root : $inner;
            if ($hasRoot) $payload[$key] = $identity[$key];
            if ($hasSession) $session[$key] = $identity[$key];
        }
        if ($identity['session_id'] === null) {
            ReplayEvidence::reject('debug_session_id_missing');
        }
        $initial = $session['initial_min_state'];
        if (!is_array($initial['context'] ?? null)) {
            ReplayEvidence::reject('initial_context_missing');
        }
        $initial['timestamp'] = ReplayEvidence::timestamp($initial['timestamp'] ?? null, 'initial_min_state.timestamp');
        $steps = [];
        $normalized = [];
        foreach ($session['steps'] as $row) {
            if (!is_array($row)) ReplayEvidence::reject('step_invalid');
            $item = ReplayEvidence::stepFromArray($row);
            $row['timestamp'] = $item->timestamp;
            $steps[] = $item;
            $normalized[] = $row;
        }
        $final = $session['final'] ?? null;
        if ($final !== null && !is_array($final)) ReplayEvidence::reject('recorded_final_invalid');
        if ($final !== null && array_key_exists('timestamp', $final)) {
            $final['timestamp'] = ReplayEvidence::timestamp($final['timestamp'], 'final.timestamp');
        }
        $request = new ReplayRequest(
            ReplayMode::STRICT,
            ReplayEvidence::integer($initial['node_id'] ?? null, 'initial_min_state.node_id'),
            $initial['context'],
            $initial['timestamp'],
            $steps,
            graphCode: $identity['graph_code'],
            flowId: $identity['flow_id'],
            engineVersion: $identity['engine_version'],
            graphVersion: $identity['graph_version'],
            dslVersion: $identity['dsl_version'],
            recordedFinal: $final,
            expectedTerminal: null,
        );
        // Validate the complete evidence before filtering, including
        // omitted steps. Never sort malformed history into a valid trace.
        ReplayEvidence::reconstruct($request);
        if ($step !== null && ($rangeStart !== null || $rangeEnd !== null)) {
            ReplayEvidence::reject('ambiguous_step_selector');
        }
        $selected = $step !== null || $rangeStart !== null || $rangeEnd !== null;
        if ($selected) {
            $start = $step ?? $rangeStart ?? 0;
            $end = $step ?? $rangeEnd ?? count($steps) - 1;
            if ($start < 0 || $end < $start || $end >= count($steps)) {
                ReplayEvidence::reject('step_range_invalid');
            }
            $normalized = array_slice($normalized, $start, $end - $start + 1);
            // A filtered export is a view of the original evidence, not a
            // standalone executable trace. Segment reconstruction is a
            // separate contract.
            $payload['export_scope'] = 'inspection_window';
            $payload['window'] = ['start_step' => $start, 'end_step' => $end, 'source_step_count' => count($steps)];
        } else {
            $payload['export_scope'] = 'full_trace';
        }
        $payload['version'] = '1.0';
        foreach (['engine_version', 'graph_code', 'flow_id', 'graph_version'] as $key) {
            $payload[$key] = $identity[$key];
        }
        if ($identity['dsl_version'] !== null) $payload['dsl_version'] = $identity['dsl_version'];
        $session['session_id'] = $identity['session_id'];
        $session['graph_code'] = $identity['graph_code'];
        $session['flow_id'] = $identity['flow_id'];
        $session['initial_min_state'] = $initial;
        $session['steps'] = $normalized;
        $session['final'] = $final;
        $payload['session'] = $session;
        return $payload;
    }

    public function exportAsJson(array $payload, ?int $step = null, ?int $rangeStart = null, ?int $rangeEnd = null): string
    {
        return (new SessionStatePersistenceSerializer())->encode($this->export($payload, $step, $rangeStart, $rangeEnd));
    }
}
