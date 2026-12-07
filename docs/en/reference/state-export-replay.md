---
title: State export and replay contracts
description: StateExport, complete debug traces, inspection windows, replay inputs, evidence levels and divergence results.
---

Formats and signatures for `ExecKernel\Application\StateExport\StateExporter` and `ExecKernel\Replay`. See [Replay and state export](https://docs.execkernel.org/guides/replay-and-export/) for capture and comparison procedures.

## Artifact formats

| Artifact | Evidence | Supported operation |
| --- | --- | --- |
| StateExport, `export_version: "1.0.0"` | Current node/context, visited node IDs and used edge IDs; optional supplied timeline and time configuration. | Inspection. With an explicit fixed clock and a complete path, construction of a reevaluation scenario. It does not recover earlier context values. |
| Debug trace, `version: "1.0"`, `export_scope: "full_trace"` | Initial state, consecutive steps with availability, condition results, context changes and timestamps; optional final boundary. | Strict reconstruction and selection of a comparison interval with its real prefix. |
| Debug export with `export_scope: "inspection_window"` | Selected original steps plus window metadata. Its initial and final boundaries still belong to the full source trace. | Inspection of that slice. It is rejected as a new complete trace. |
| `ReplayRequest` | Typed input, selected mode, graph references, initial evidence and `ReplayStep` objects. | `ReplayEngine::replay(): ReplayResult`. |
| `ReplayResult` | Reconstructed or reevaluated state, evidence label, history and divergence report. | Interpretation of what was checked, attempted and compared. It is a PHP result object, not an HTTP response schema. |

Example artifacts: [StateExport](https://docs.execkernel.org/examples/reference/state-export-replay-export.json), [complete trace](https://docs.execkernel.org/examples/reference/state-export-replay-trace.json), [inspection window](https://docs.execkernel.org/examples/reference/state-export-replay-window.json), [result properties](https://docs.execkernel.org/examples/reference/state-export-replay-result.json). The trace explicitly records two steps (10 → 20 → 30, edges 101 and 102); its times and context changes are not inferred from the export.

## StateExporter

Constructor (all optional):

```php
new StateExporter(
    ?array $timeline = null,
    ?array $contextPolicy = null,
    ?array $timeSnapshot = null,
    ?string $engineVersion = null,
    ?string $sessionId = null,
);
```

`export(Graph $graph, SessionState $sessionState, string $lang): array` returns the structure below. `exportAsJson(...): string` serializes that same structure. Export checks the state's graph code and the existence of its current node in the graph; callers must supply the intended revision.

| Field | Type and origin |
| --- | --- |
| `export_version` | Literal `"1.0.0"`. |
| `graph_code` | Canonical graph code. |
| `flow_id` | Numeric identity from the state, or null. |
| `current.node_id` | Integer current node ID. |
| `current.is_terminal` | Boolean from the graph node. |
| `current.available_edges` | Integer IDs of structural outgoing edges. This exporter does not evaluate conditions to filter them. |
| `current.metadata` | Optional `title`, `subtitle` and `description`. Language lookup uses the requested language, then the graph default, then the first metadata entry. |
| `history.visited_nodes` | Ordered integer node IDs. |
| `history.used_edges` | Ordered integer edge IDs. |
| `history.timeline` | Optional array whose entries must be arrays. Preserves keys and normalizes each entry's `ts` when present. The exporter does not synthesize per-step history. |
| `context.values` | The state's current context map. |
| `session_id` | Included when supplied to the exporter. |
| `versions` | Optional nonempty map of `engine_version`, `graph_version`, `dsl_version` and `schema_version`. Engine version comes from the exporter; graph/DSL versions prefer state values over graph values. |
| `time_snapshot` | Optional supplied map; its `timestamp` is normalized to an integer instant. |
| `context_policy` | Optional supplied map; its `expires_at` is normalized when present. |

The fixed-clock export used in the example contains:

```json
{
  "export_version": "1.0.0",
  "graph_code": "replay-contract",
  "flow_id": 7,
  "current": {
    "node_id": 30,
    "is_terminal": true,
    "available_edges": []
  },
  "history": {
    "visited_nodes": [10, 20, 30],
    "used_edges": [101, 102]
  },
  "context": {"values": {"reviewed": true}},
  "session_id": "replay-session",
  "versions": {
    "engine_version": "1.0.0",
    "graph_version": "1.0.0",
    "dsl_version": "1.0",
    "schema_version": "1.0"
  },
  "time_snapshot": {"mode": "fixed", "timestamp": 1767225600}
}
```

This document says that the final context has `reviewed: true`. The two history lists do not say when that value changed.

## Complete debug trace

`DebugReplayExporter` exposes:

```php
export(
    array $payload,
    ?int $step = null,
    ?int $rangeStart = null,
    ?int $rangeEnd = null,
): array

exportAsJson(
    array $payload,
    ?int $step = null,
    ?int $rangeStart = null,
    ?int $rangeEnd = null,
): string
```

It validates and normalizes a complete source before selecting any window. A supplied `version` must be `"1.0"`. Input `export_scope` must be absent or `full_trace`, and a source with `window` is rejected.

| Location | Required evidence or restriction |
| --- | --- |
| Root/session identity | `graph_code`, `flow_id`, `graph_version`, `dsl_version`, `engine_version` and session identity are resolved across the root and session representations. Conflicting declarations are rejected. Session identity must resolve to a nonempty ID. |
| `session.initial_min_state` | Array containing integer `node_id`, context map `context` and an explicit `timestamp`. |
| `session.steps` | A list of consecutive step objects with the fields below. |
| `session.final` | Optional recorded boundary. When provided, its node and any supplied context, timestamp or terminal evidence must agree with reconstruction. |
| Normalized output | `version: "1.0"` and `export_scope: "full_trace"`, unless a window was requested. |

The JSON step field names correspond to the PHP `ReplayStep` properties as follows:

| Trace field | PHP property | Strict evidence |
| --- | --- | --- |
| `step_number` | `stepNumber: int` | Consecutive number, beginning at the request's `firstStepNumber`. |
| `node_before` | `nodeBefore: int` | Must equal the preceding reconstructed node. |
| `node_after` | `nodeAfter: int` | Recorded destination. |
| `selected_edge` | `selectedEdge: ?int` | Strict reconstruction requires a selected edge and a successful transition. |
| `available_edges` | `availableEdges: ?array` | List of distinct integer IDs containing the selected edge. |
| `context_diff` | `contextDiff: array` | Declarative context changes applied by shallow replacement. |
| `timestamp` | `timestamp: ?int` | Explicit nondecreasing instant. |
| `evaluated_conditions` | `evaluatedConditions: ?array` | List of recorded outcomes; an empty list is valid for an edge with no conditions. |
| `edge_block_reason` | `edgeBlockReason: ?string` | Optional token. A blocked step cannot serve as a successful strict transition. |

A condition outcome has integer `edge_id`, a rule name `rule` using lowercase letters, digits or underscores, boolean `result`, and optional array `details`. An available edge cannot carry a recorded rejecting outcome. A historical graph enables verification of edge endpoints and the recorded condition sequence as well.

The PHP constructor permits null defaults for `availableEdges`, `timestamp` and `evaluatedConditions`, with `contextDiff = []` and `edgeBlockReason = null`. Those defaults support different request modes; they do not supply missing strict evidence.

Trace timestamp normalization accepts an integer, a canonical decimal string, or an explicit ISO 8601 instant with timezone and whole seconds. Relative time and ambiguous local timestamps do not establish replay evidence.

### Inspection windows

Selectors are zero-based and inclusive. `step` selects one step and cannot be combined with either range argument. A missing range start defaults to 0; a missing end selects the last step. Negative, reversed and out-of-range selectors are rejected.

A selection of step 1 from the example adds:

```json
{
  "export_scope": "inspection_window",
  "window": {
    "start_step": 1,
    "end_step": 1,
    "source_step_count": 2
  }
}
```

The fragment above describes the changed envelope fields. The [complete window document](https://docs.execkernel.org/examples/reference/state-export-replay-window.json) retains the source's initial and final state and only slices `session.steps`. Its lone step begins at node 20, while its source initial state is node 10. Replay from a selected interval therefore starts with the complete trace and reconstructs the prefix through `ReplayScenario`.

## ReplayMode and ReplayRequest

`ReplayMode::STRICT` has value `strict`. `ReplayMode::REEVALUATION` has value `reeval`.

| Property | Strict | Reevaluation |
| --- | --- | --- |
| Meaning | Reconstruct the recorded transitions and validate their consistency. | Apply selected choices against a target graph and compare recorded evidence where available. |
| Graph | Optional historical graph for structural checks. | Required target graph. |
| Rule execution | No live condition evaluation. | Target conditions on selected edges are evaluated. |
| Evidence level | `trace_consistency` without a historical graph; `graph_consistency` with one. | `counterfactual`. Source evidence remains identified separately in `sourceMetadata`. |
| Missing or inconsistent input | Rejected as invalid replay evidence. | Invalid input is rejected; a valid attempted comparison can report divergences. |
| External effects | Reconstruction does not invoke navigation effects. | An isolated replay navigator is used; enabling effects or webhooks is rejected. |

`ReplayRequest` requires `mode: ReplayMode`, `initialNodeId: int`, `initialContext: array`, `initialTimestamp: int` and `steps: ReplayStep[]`. Its remaining constructor fields are:

| Field | Type | Default and use |
| --- | --- | --- |
| `graph` | `?Graph` | null; historical graph in strict mode, target in reevaluation. |
| `graphCode`, `graphVersion`, `dslVersion` | `?string` | null; explicit identity assertions. |
| `flowId` | `?int` | null; numeric identity. Graph code takes precedence for target identity. |
| `engineVersion` | `?string` | null; reevaluation asserts equality with the replay engine's configured version when provided. |
| `allowSideEffects`, `allowWebhooks` | `?bool` | null; reevaluation rejects either value being `true`. |
| `recordedFinal` | `?array` | null; recorded boundary evidence for validation or comparison. |
| `expectedTerminal` | `?bool` | `true` in direct construction. The scenario factories use null, allowing a valid interval to end before a terminal node. |
| `firstStepNumber` | `int` | 0; first step number of the selected interval. |
| `initialHistory` | `?array` | null; prefix `nodes` and `edges` when starting after the source beginning. |
| `createdAt`, `lastTransitionAt` | `?int` | null; session temporal origin and last transition at the selected boundary. |
| `fixedEvaluationTimestamp` | `?int` | null; fixed clock for a state-export scenario. |
| `sourceMetadata` | `array` | `[]`; provenance, source evidence and comparison scope. |

`ReplayRequest` copies declarative arrays, requires a list of `ReplayStep` objects and valid identity tokens. Constructor: `new ReplayEngine(Navigator $navigator, string $engineVersion = '1.0.0')`; version is explicit, not inferred from a package.

### Prefix and time requirements

A prefix contains integer node and edge lists, with one more node than edges. Its edge count must match `firstStepNumber`, and its last node must match `initialNodeId`. A historical graph can check those connections during reconstruction.

Reevaluation with a prefix additionally requires a valid target path from the root, without a repeated edge or an earlier terminal node, and consistent temporal boundaries: `createdAt ≤ lastTransitionAt ≤ initialTimestamp`. Without a prefix, a reevaluation request must begin at the target root with step number 0.

Each reevaluated step uses its explicit timestamp or the request's fixed clock. Time cannot move backwards. Under a fixed clock, supplied step timestamps must agree with it. These rules prevent the current wall clock from silently replacing recorded time.

## ReplayScenario

`ReplayScenario::fromTrace` has this signature:

```php
fromTrace(
    array $source,
    ReplayMode $mode,
    ?Graph $target = null,
    ?Graph $historicalGraph = null,
    ?int $start = null,
    ?int $end = null,
    array $overrides = [],
    ?string $engineVersion = null,
    ?bool $allowSideEffects = null,
    ?bool $allowWebhooks = null,
): ReplayRequest
```

Validates the full trace before selection. Inclusive zero-based bounds; reconstructs the prefix state/history/times and preserves original step numbers.

Strict: overrides rejected; any target must be the same object as historicalGraph. Reevaluation: target required, historicalGraph optional for source verification.

Overrides replace reconstructed context keys at the selected boundary. Later recorded diffs can replace them again. `sourceMetadata` records override keys and source hash.

`fromStateExport` instead accepts:

```php
fromStateExport(
    array $source,
    Graph $target,
    ?int $start = null,
    ?int $end = null,
    array $overrides = [],
    ?string $engineVersion = null,
    ?bool $allowSideEffects = null,
    ?bool $allowWebhooks = null,
): ReplayRequest
```

State-export scenarios require `history.visited_nodes`, `history.used_edges`, context values, `time_snapshot.mode: fixed` and timestamp. Start must be 0 (`state_scenario_prefix_unavailable` otherwise); end can bound the path. Exported context becomes initial scenario input.

The source is marked `source_kind: state_export_scenario`, `source_evidence_level: scenario_only` and `comparison_scope: scenario_path_only`. It has no recorded final historical boundary. The export's nested `versions` map is descriptive metadata; this factory reads optional source-version assertions from top-level keys rather than unpacking that map. The target graph and explicit engine-version argument supply the target assertions.

## Reevaluation limits and divergences

Reevaluation supports deterministic built-in conditions on the selected edges. A `custom_rule` or an unsupported rule family on those edges raises a non-deterministic-rule error. The replay navigator isolates runtime callbacks; `allowSideEffects: true` or `allowWebhooks: true` is rejected with reason `replay_effects_forbidden`.

Comparison scope: selected edges, recorded outcomes and selected boundary, not equivalence of unselected paths.

| Divergence type | Meaning |
| --- | --- |
| `edge_missing` | A selected edge is absent from the target. |
| `edge_source_mismatch` | The edge no longer starts at the current target node. |
| `terminal_before_step` | The target is already terminal before the next selected transition. |
| `edge_blocked` | Target evaluation rejects the selected edge. |
| `node_after_mismatch` | A completed target transition reaches a different node. |
| `rule_order_mismatch` | Recorded and actual selected-edge condition order differ. |
| `rule_missing` | A recorded condition occurrence has no target counterpart. |
| `rule_outcome_mismatch` | The condition result or compared details differ. |
| `rule_unexpected` | The target produced an additional condition occurrence. |
| `final_context_mismatch` | A complete comparison reaches a different final context. |
| `terminal_mismatch` | Terminal evidence differs at the compared boundary. |

Rule occurrences are matched in order, including repeated rule families. Timing detail `duration_ms` is excluded from outcome comparison; value types and other compared details retain their meaning. Structural stops and blocked edges can end the attempted path. A destination mismatch retains the target state reached by that completed transition.

## ReplayResult

| Property | Type and interpretation |
| --- | --- |
| `mode` | `ReplayMode`; its string value is `strict` or `reeval`. |
| `finalNodeId`, `finalContext` | Reconstructed or actually reached target node/context. |
| `steps` | The request's selected steps. This is not a log claiming that every selected step executed. |
| `divergenceReport.divergences` | List of `ReplayDivergence` objects. Each has `stepNumber`, `type`, `expected`, `actual` and `details`. |
| `evidenceLevel` | Nullable string: `trace_consistency`, `graph_consistency` or `counterfactual` for these engine paths. |
| `terminalVerified` | Nullable boolean describing the checked terminal status; without a historical graph strict reconstruction cannot establish it. |
| `finalTimestamp` | Nullable integer instant at the result boundary. |
| `recordedFinal` | Nullable recorded boundary; strict results retain it. |
| `reconstructedHistory` | Nullable `nodes`/`edges` history, including a reconstructed prefix. Reevaluation reports the target path reached. |
| `sourceMetadata` | Source kind/hash, source identities, window, source evidence level, override keys and comparison scope when built through a scenario factory. |
| `targetGraphCode`, `targetGraphVersion`, `targetDslVersion`, `targetEngineVersion` | Nullable target identities, populated by reevaluation. |
| `attemptedStepCount`, `completedStepCount` | Nullable integer counts. An edge blocked during navigation is attempted but not completed. Pre-navigation structural stops do not count as attempts. |
| `timeBasis` | Nullable; reevaluation uses `explicit_steps` or `fixed_scenario`. |
| `historicalComparisonComplete` | Nullable boolean. A false value can reflect missing comparison evidence or an early stop; a state-export scenario cannot establish a full historical comparison. Strict results leave this reevaluation field null. |
| `stopReason` | Nullable divergence reason that stopped the selected path. |

Example fixture: strict replay of [1, 1] with historical graph gives node 30, history [10, 20, 30], `graph_consistency` and no divergence. Target revision 1.1.0 reaches node 40:

```json
{
  "stepNumber": 1,
  "type": "node_after_mismatch",
  "expected": 30,
  "actual": 40,
  "details": {"edge_id": 102}
}
```

Result: `finalNodeId: 40`, attempted/completed 1/1, `counterfactual`, `stopReason: node_after_mismatch`, `historicalComparisonComplete: false`. [Full result fixture](https://docs.execkernel.org/examples/reference/state-export-replay-result.json).

## Replay middleware and required ports

The embedded replay HTTP adapter is independent of the standalone service. It uses the [Core request and response objects](https://docs.execkernel.org/reference/core-http-replay-middleware/#request-and-response-objects) and its own evidence store. It has no automatic SDK/API version validator.

`ReplayHttpMiddleware` has the following constructor:

| Parameter | Type and default |
| --- | --- |
| `replayEngine` | Required `ExecKernel\Replay\ReplayEngine`. |
| `sessionStore` | Required `ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface`. |
| `graphLoader` | Required `GraphLoaderInterface`. |
| `engine` | Required core `ExecKernel`. |
| `graphCodeResolver` | `?GraphCodeResolverInterface = null`. |
| `responses` | `?ReplayHttpResponseFactory = null`. |
| `validator` | `?ReplayRequestValidator = null`. |
| `exporter` | `?DebugReplayExporter = null`. |

Its public entry is `handle(HttpRequest $request): HttpResponse`. The evidence store is a different interface from the live session store:

```php
loadDebugReplayTrace(string $sessionId): ?array
loadStateExport(string $sessionId): ?array
saveComparisonReport(string $sessionId, array $report): void
loadComparisonReport(string $sessionId): ?array
```

The evidence/report-store implementation owns durability, concurrency and retention. `GraphCodeResolverInterface::resolveGraphCode(int $flowId): string` resolves a numeric target.

Strict replay reconstructs the trace without loading a target graph. Through this middleware it has no historical graph object, so the evidence level is `trace_consistency` and terminal verification can be null. Reevaluation loads the selected target and checks it against the requested identity. Neither operation updates a live session. Comparison additionally writes a report and requires an exact readback, including its unique report ID, before acknowledging success.

## Replay routes and selectors

| Method and path | Operation |
| --- | --- |
| `GET /api/replay/{session_id}` | Export a complete trace or an inspection window. Query only; a non-empty body is rejected. |
| `POST /api/replay/session/{session_id}` | Replay the complete stored source. Body only; query fields and range selectors are rejected. |
| `POST /api/replay/partial` | Replay a selected inclusive window. Requires body `session_id`, `start_step` and `end_step`. |
| `POST /api/replay/compare` | Reevaluate against a target and confirm a comparison report. Requires body `session_id`. |

A path ID must occupy one segment. A body/query `session_id` supplied alongside the path must match. Replay uses the path value supplied in `HttpRequest`; the host controls any prior URL decoding. Unknown routes/methods produce a malformed-request error.

### Export query

| Field | Accepted value |
| --- | --- |
| `step` | One non-negative representable integer or decimal-digit string. |
| `range` | String `start-end`; bounds are inclusive and non-negative, and start must not exceed end. |
| `mode` | Optional `strict` or `reeval` string. Validated but does not execute replay or change the export operation. |

`step` and `range` are mutually exclusive. Export rejects execution selectors `start_step`, `end_step` and `replay_mode`. It validates the complete trace before selecting rows. A filtered result has `export_scope: "inspection_window"` and window metadata; it is a view for inspection, not a standalone executable trace. The unfiltered result has `export_scope: "full_trace"`.

### Execution body

| Field | Type, default and meaning |
| --- | --- |
| `replay_mode` | `strict` by default for session/partial. Compare always uses `reeval` and rejects another explicit value. |
| `source_kind` | `debug_trace` by default; `state_export_scenario` requires reevaluation. |
| `graph_code` | Optional non-empty string target selector. In reevaluation it takes precedence over an explicit `flow_id`. |
| `flow_id` | Optional JSON integer. Used through the resolver when no explicit graph code selects the target. |
| `graph_version`, `dsl_version`, `engine_version` | Optional non-empty identity strings. In strict mode supplied values must agree with the historical source; in reevaluation graph/DSL identities are checked against the loaded target. |
| `start_step`, `end_step` | Optional non-negative integers or decimal-digit strings. Both required for partial; forbidden on the full-session route; optional on compare. |
| `overrides` | Object with only optional `context`. Context overrides use string keys; omitted/null context means no overrides. A non-empty override is rejected in strict mode. |
| `allow_side_effects`, `allow_webhooks` | Optional booleans or null. True is rejected by this HTTP boundary. Omission, null or false does not enable effects. |

Execution rejects export selectors `step`, `range` and `mode`. Other unspecified fields are not a supported extension contract; the validator is not a blanket unknown-field rejection mechanism.

For reevaluation, target selection uses an explicit graph code, otherwise an explicit numeric flow ID through the resolver, otherwise historical graph identity. Strict mode checks historical identity instead of loading a target. A state-export scenario also requires fixed-clock scenario evidence and a window starting at zero; it cannot supply a missing historical prefix.

## Request examples and returned fields

Examples use the expense-review scenario from [Replay and state export](https://docs.execkernel.org/guides/replay-and-export/): session `expense-example`, edges 101 (10 → 20) and 102 (20 → 30), final amount 120. Load the [recorded trace fixture](https://docs.execkernel.org/examples/state/evidence-trace.json) into the evidence store and the [graph definition](https://docs.execkernel.org/examples/guides/evidence-expense-graph.json) for reevaluation. The fixture retains its original runtime label.

| Operation | Minimal request data for that evidence |
| --- | --- |
| Export second step | `GET /api/replay/expense-example?range=1-1` with an empty body. |
| Full strict replay | `POST /api/replay/session/expense-example` with `{"replay_mode":"strict"}`. |
| Partial strict replay | `POST /api/replay/partial` with `{"session_id":"expense-example","start_step":1,"end_step":1}`. |
| Compare original target | `POST /api/replay/compare` with `{"session_id":"expense-example","graph_code":"expense-review","engine_version":"0.2.0","allow_side_effects":false,"allow_webhooks":false}`. |

Export returns `{trace_id, replay}`. Execution returns these fields:

| Group | Fields and meaning |
| --- | --- |
| Always | `trace_id: string`, `session_id: string`, `mode: string`, `final_node_id: int`, `final_context: array`, `steps: list`, `divergences: list`, `has_divergences: bool`. |
| Evidence result | When an evidence level exists: `evidence_level`, nullable `terminal_verified` and `final_timestamp`, nullable `reconstructed_history`. |
| Target reevaluation | When a target exists: `target_graph_code`, nullable target graph/DSL/engine versions, `attempted_step_count`, `completed_step_count`, `time_basis`, `historical_comparison_complete` and nullable `stop_reason`. |
| Confirmed comparison | `report_id: string` and `report_write_confirmed: true`. |
| Source metadata | `source_kind`, `source_hash`, source graph/flow/version fields, `window`, `source_step_count`, `source_evidence_level`, `override_keys`, `comparison_scope` and `uncompared_alternative_outcomes`. |

A step row contains `step_number`, `node_before`, `node_after`, `selected_edge`, `available_edges`, `context_diff`, `timestamp` and `evaluated_conditions`. A divergence contains `step_number`, `type`, `expected`, `actual` and `details`.

Strict example: node 30, context `{"amount":120}`, no divergence, `trace_consistency`, `terminal_verified: null`. Step-1 replay reconstructs the prefix. Compare uses `reeval` and confirms the stored report. HTTP 200 can contain divergences or an early stop.

Download the [complete Core HTTP exchanges](https://docs.execkernel.org/examples/reference/core-http-exchanges.json) for replay/export/compare, live operations and errors. The recorded fixtures retain their original versions, IDs and times.

## Replay HTTP errors

Core errors: `error.ek_code`, catalog message, severity, filtered context, nullable hint, HTTP status and trace ID. Example invalid range on the full-session route:

```json
{
  "error": {
    "ek_code": "EK-API-001",
    "message": "Invalid request.",
    "severity": "BLOCKER",
    "context": [],
    "hint": null,
    "http": 400,
    "trace_id": "3f930e212f99f985"
  },
  "trace_id": "3f930e212f99f985",
  "session_id": "expense-example"
}
```

| Failure | Typical code/status |
| --- | --- |
| Malformed replay input or selector | `EK-API-001` / 400. |
| Required replay field absent | `EK-API-002` / 400. |
| Missing/inconsistent replay evidence or forbidden replay effects | `EK-REPLAY-001` / 400. |
| Unconfirmed comparison-report write | `EK-SYS-002` / 500, with `report_write_confirmed: false` in error context. |

`ErrorHttpMapper` uses its explicit map, then the domain exception's valid HTTP status; `EK-SYS-*` and `EK-INT-*` are server errors. Other throwables map to 500. Replay errors use catalogue messages and do not dispatch through live engine observers.

Replay generates a fresh trace ID rather than adopting incoming trace headers. Use [Error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/) when interpreting failures across surfaces.
