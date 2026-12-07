---
title: "Migration plan format"
description: "Migration identity, source binding, action fields, publication restrictions and verified compensation artifacts."
---

Ordered changes to a graph snapshot, with source binding and optional compensation. See [Publishing graph changes](https://docs.execkernel.org/production/publishing-changes/) for the application procedure.

## Plan document

The parser accepts JSON or YAML. File extensions `.json`, `.yaml` and `.yml` select the format; without an explicit format, content beginning with `{` or `[` is attempted as JSON and other content as YAML. YAML requires an available supported parser.

| Field | Type and presence | Contract |
|---|---|---|
| `version` | Required string | Migration identity in `X.Y.Z-mig.N` form. It must advance the source snapshot's migration ledger. |
| `author` | Optional string or `null` | Attribution, with no execution effect. |
| `description` | Optional string or `null` | Description, with no execution effect. |
| `actions` | Required nonempty list of objects | Applied in list order. Each object has a recognized `type`. |
| `source_snapshot_hash` | Optional string or `null` | Exactly 64 lowercase hexadecimal characters. When present, it must equal `MigrationSnapshot::hash($sourceSnapshot)`. |

JSON duplicate keys, an object used in place of the `actions` list, unknown action names and an empty action list are rejected. Parsing does not establish that an action's referenced node or edge exists; that is checked against the snapshot during validation.

The numeric components of `version` must fit the supported integer range. The ledger `applied_migrations` is a list of migration versions in strictly increasing numeric order. Counters with different zero padding, such as `mig.1` and `mig.001`, identify the same numeric position and cannot be applied twice.

### Migration version, source hash and graph version

| Value | Meaning |
|---|---|
| Plan `version` | Records which migration was applied. |
| Plan `source_snapshot_hash` | Binds the plan to the exact source snapshot, including its ledger, collection order and value types. Use `MigrationSnapshot::hash()` rather than hashing a pretty-printed JSON file. |
| Snapshot `graph_version` | Identifies the graph revision represented by the snapshot. |
| `UpgradeExportRequest::targetGraphVersion` | Explicit destination revision supplied to the publication pipeline. It must be valid SemVer and strictly later than the source graph revision. |

`MigrationApplier::apply()` does not derive a target graph version from the migration name and does not change `graph_version` automatically. The pipeline materializes the actions, then assigns the separately requested target version.

## Node and presentation actions

IDs are integers, not numeric strings. “Pipeline” denotes admission by the publication action check; all other validation still applies.

| Action | Required fields after `type` | Optional fields and effect | Pipeline |
|---|---|---|---|
| `ADD_NODE` | `nodeId: int`, `metadata: array` | `is_terminal: bool`. Adds the node and its metadata. Empty metadata is allowed at this action boundary, subject to resulting graph validation. | Yes |
| `REMOVE_NODE` | `nodeId: int` | Node must exist and have no incident edges at this point in the plan. Removes its metadata and outputs as well. Strict mode rejects an active node. | Yes |
| `UPDATE_NODE_METADATA` | `nodeId: int`, `metadata: array` | Replaces all metadata rows for that node. | Yes |
| `RENAME_NODE` | `nodeId: int`, `title: string` | `lang` may be omitted if the snapshot has `default_lang`. Changes a localized title, never the ID. | Yes |
| `MARK_AS_TERMINAL` | `nodeId: int` | Sets terminal state to `true`. Strict mode rejects changing an active node. | Yes |
| `SET_NODE_TERMINAL` | `nodeId: int`, `is_terminal: bool` | Sets either terminal state; strict mode rejects a change on an active node. | Yes |
| `SET_TITLE` | `nodeId: int`, `lang: string`, `value: string` | Updates this field in the language row. | Yes |
| `SET_SUBTITLE` | `nodeId: int`, `lang: string`, `value: string` | Uses the supplied value. | Yes |
| `SET_DESCRIPTION` | `nodeId: int`, `lang: string`, `value: string` | Uses the supplied value. | Yes |
| `ADD_TRANSLATION` | `nodeId: int`, `lang: string`, at least one non-null `title`/`subtitle`/`description` string | Upserts the language row. Unspecified presentation fields become `null`. | Yes |
| `REMOVE_TRANSLATION` | `nodeId: int`, `lang: string` | Removes the matching metadata language row if present. | Yes |

Except for `ADD_NODE`, these actions require an existing node. A title/value required by a field-setting action must be a nonempty string.

`metadata` accepts language rows or per-field language maps (`title/subtitle/description`). Equivalent fragments:

```json
[
  {"lang": "en", "title": "Review request"}
]
```

```json
{"title": {"en": "Review request"}}
```

Rows use nonempty language strings; title, subtitle and description values are strings or `null`. Omitted presentation fields normalize to `null`. A replacement action replaces the node's complete metadata collection, so include every language you intend to retain.

## Edge and rule actions

| Action | Required fields after `type` | Effect and restrictions | Pipeline |
|---|---|---|---|
| `ADD_EDGE` | `edgeId: int`, `from: int`, `to: int` | Both nodes must exist. Optional `labels: array` and `rules: array` add declarations for the edge. | Yes |
| `REMOVE_EDGE` | `edgeId: int` | Removes the edge, its labels and its conditions. Strict mode rejects an active edge. | Yes |
| `UPDATE_EDGE_RULES` | `edgeId: int`, `rules: array` | Replaces all conditions on the edge. Strict mode rejects an active edge. | Yes |
| `UPDATE_EDGE_LABELS` | `edgeId: int`, `labels: array` | Replaces all labels on the edge. | Yes |
| `REMAP_EDGE_TARGET` | `edgeId: int`, `newTo: int` | Destination node must exist. Strict mode rejects an active edge. | Yes |
| `ADD_RULE` | `edgeId: int`, `rule: array` | Adds one condition. Strict mode rejects a duplicate or an active edge. | Yes |
| `REMOVE_RULE` | `edgeId: int`, `rule: array` | Requires exactly one match by rule family, exact parameters and, if supplied, version. Strict mode rejects an active edge. | Yes |
| `PATCH_RULE` | `edgeId: int`, `rule: array` | Requires exactly one existing condition of that rule family. Replaces its parameters in place; an optional version updates that field. Strict mode rejects an active edge. | Yes |
| `DISABLE_EDGE` | `edgeId: int` | Adds the existing edge ID to the snapshot's `disabled_edges` bookkeeping. Strict mode rejects an active edge. | **No** |
| `ENABLE_EDGE` | `edgeId: int` | Removes the existing edge ID from `disabled_edges`. | **No** |

Every edge action except `ADD_EDGE` requires an existing edge. An edge added earlier in the plan can be referenced by a later action.

`labels` accepts a language/text map such as `{"en":"Continue"}` or a list such as `[{"lang":"en","text":"Continue"}]`. Both language and text must be nonempty strings. `UPDATE_EDGE_LABELS` with an empty list removes all labels for that edge.

A nested `rule` payload identifies its family with `rule`, with parameters under `params`. Combining a `params` wrapper with extra parameter fields is ambiguous and rejected. Optional `edge_id` must agree with the outer `edgeId`; optional `version` is retained.

Replace the parameters of the unique `context_value` on edge 101:

```json
{
  "type": "PATCH_RULE",
  "edgeId": 101,
  "rule": {
    "rule": "context_value",
    "params": {"key": "reviewed", "operator": "==", "value": true}
  }
}
```

Multiple matching rule occurrences are rejected; there is no occurrence-index selector. `PATCH_RULE` replaces parameters rather than merging keys. See [Rule parameters](https://docs.execkernel.org/reference/rules-condition-parameters/).

In loose mode, adding an existing node, edge or identical rule can be a no-op only when the requested declaration agrees with what already exists. Loose mode does not turn contradictory duplicate declarations into updates. A rule with the same family and parameters but a conflicting version is rejected.

## Version-catalogue actions

| Action | Fields | Snapshot effect | Pipeline |
|---|---|---|---|
| `CREATE_FLOW_VERSION` | `value: string` | Adds a SemVer entry to `flow_versions`. | **No** |
| `DEPRECATE_FLOW_VERSION` | `value: string` | Requires an existing entry and removes it. Clears `default_flow_version` if it selected that entry. | **No** |
| `SET_DEFAULT_FLOW_VERSION` | `value: string` | Requires an existing entry and selects it as `default_flow_version`. | **No** |

These actions and `DISABLE_EDGE`/`ENABLE_EDGE` are recognized by the format and the snapshot applier. The publication pipeline rejects all five through `UpgradeGraphExport::assertRuntimeActions()` because they do not have a verifiable runtime effect through this path. It also rejects a candidate with nonempty `disabled_edges`. That field does not disable navigation at runtime.

Catalogue actions neither select `targetGraphVersion` nor publish revisions. No action migrates running sessions.

## Source snapshot and validation

`MigrationValidator::validate(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): void` validates source shape, source binding, migration ordering and the action sequence, then validates the resulting graph.

| Snapshot data | Requirement |
|---|---|
| `engine_version`, `graph_code`, `graph_version`, `dsl_version`, `schema_version` | Nonempty strings required for graph validation. Graph versions and model versions are interpreted by their respective contracts. |
| `nodes` / `edges` | Lists of declarations with unique integer IDs. Structural references must remain valid. |
| `metadata`, `labels`, `outputs`, `conditions` | When present, lists of declaration rows. Their resulting values undergo graph validation. |
| `active_nodes` / `active_edges` | Explicit lists required in strict mode. IDs must exist and cannot repeat. Your application supplies these facts; the validator does not inspect a live session store. |
| `disabled_edges` | Optional list of distinct existing edge IDs for snapshot bookkeeping; not a runtime restriction. |
| `flow_versions` | Optional list of distinct valid SemVer strings. |
| `default_flow_version` | Optional `null` or an entry present in `flow_versions`. |
| `applied_migrations` | Optional list, default `[]`, following the ordering rules above. |

Actions are validated sequentially: remove referencing edges before nodes; add nodes before referencing edges. Final graph validation still applies.

`MigrationApplier::apply(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): array` returns a detached new snapshot and appends the migration version. It validates before and after applying. It does not write a repository or mutate the caller's source array.

## Minimal bound plan

Bound example: node 10 English title `Review` → `Review request`, with [source snapshot](https://docs.execkernel.org/examples/reference/migration-plan-source.json).

```json
{
  "version": "1.0.0-mig.1",
  "source_snapshot_hash": "a23cb1f12e8ca983df20e75779e9f63ac810e0139bdf9dd12e65cf8d9d64343a",
  "actions": [
    {
      "type": "RENAME_NODE",
      "nodeId": 10,
      "lang": "en",
      "title": "Review request"
    }
  ]
}
```

[Complete plan](https://docs.execkernel.org/examples/reference/migration-plan-example.json) includes optional author/description. In LOOSE mode, it appends `1.0.0-mig.1` and retains graph version `1.0.0`. Target revision is selected separately.

## Compensation contract

`RollbackPlanBuilder::build(MigrationPlan $plan, array $graphSnapshot, string $rollbackVersion, ?string $author = null, ?string $description = null, CompatibilityMode $mode = CompatibilityMode::LOOSE): MigrationPlan` needs the original snapshot, not only the forward plan. It applies the forward change, builds compensating actions in reverse order, binds the compensation to the changed snapshot's hash, applies it, and compares restored content with the source.

The comparison deliberately excludes `applied_migrations` and normalizes selected absent/empty metadata fields. The ledger continues forward: compensation is another migration, not erasure of history. Collection order and meaningful value types still matter.

[Compensation plan](https://docs.execkernel.org/examples/reference/migration-plan-compensation.json): restores `Review`, ledger `1.0.0-mig.1`, then `1.0.0-mig.2`. Changed forward snapshots fail the hash check.

A syntactically reversible action may lack a faithful automatic compensation. Removing a node can remove outputs that the generated `ADD_NODE` cannot restore; replacing a missing former default cannot recover an unknown value. The builder rejects a compensation that fails its content comparison. Retain the original immutable revision and the forward candidate as evidence.

Within the publication pipeline, the compensation is rebound to the materialized target candidate and checked again. It compensates content while retaining the candidate's graph-version identity; producing the plan does not automatically republish the old revision or restore live sessions.

## Accepted aliases and legacy forms

| Action or field | Accepted alternatives |
|---|---|
| `ADD_NODE`, `SET_NODE_TERMINAL`: `is_terminal` | `isTerminal` |
| `RENAME_NODE`: `title` | `name`, `value`, `text` |
| `SET_TITLE`: `value` | `title`, `text` |
| `SET_SUBTITLE`: `value` | `subtitle`, `text` |
| `SET_DESCRIPTION`: `value` | `description`, `text` |
| Version-catalogue actions: `value` | `version` |
| Nested rule family: `rule` | `type` |

Rule operands can also appear directly beside the family name, without a `params` wrapper. Combining both forms is rejected. If several aliases are present, their values must be strictly equal.
