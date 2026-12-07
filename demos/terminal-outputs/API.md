# local execution boundary

Private Showcase BFF at /terminal-outputs/api, not the public engine API. Pinned PHP SDK, strict graph terminal-outputs ID 62103, version 1.0.0. Independent SQLite volume terminal-outputs-state and cookie ek_terminal_outputs_v (HttpOnly, SameSite=Strict, Path=/terminal-outputs/, optional Secure, visitor TTL 3600s). One run per visitor. Same transaction, ownership and recovery pattern as B02.

| Method | Path | Input |
|---|---|---|
| GET | /healthz | None |
| GET | /definition | None |
| GET | /source | None |
| GET | /workspace | None |
| GET | /run | Optional lang=en/es |
| POST | /run/start | workspaceId, lang |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang |
| POST | /run/reset | workspaceId, runId, revision, lang |

Definition: graphCode, graphRevision, checksum, rootNodeId, nodes, edges, labels (actual SDK inspect), metadata and outputDefinitions (explicit read-only projections of the same strictly loaded graph, not historical/effective payloads). The declarations carry nodeId and all six output fields.

Source: graphCode, graphRevision, checksum, exact loaded JSON and canonical SDK FlowDSL. No arbitrary file or graph selector.

Run: run:null or workspaceId, opaque runId, revision, graphCode, graphRevision, definitionChecksum, effective SDK lang, state (nodeId, isTerminal, history including overflow_policy, empty context), payload (nodeId, title, subtitle, description, extras, type, edges, outputs). Actual SDK outputs passed through unchanged: type, url, label, open_behavior, lang, content; nulls are retained. Empty list at root, one effective row at terminal. Language resolution is performed by ExecKernel, not the BFF. URL output is neutral; content/mixed and redirect label are localized. GET run and idempotent start do not change state, revision, history or SQLite snapshot. Reset creates a new run at the root and clears outputs.

No HTTP redirect or external call occurs in the BFF. The three URL-bearing output types reference the same fixed local destination. The UI allowlists the destination and interprets open_behavior explicitly; never consume arbitrary URLs or HTML. No editable outputs/context or internal engine IDs.

Writes require exact Origin, JSON object, bounded body, strict fields, valid owner/run/revision, integer edgeId. Stale revision 409; foreign/old run 404; invalid language/input/edge 400; terminal choice 409; expired workspace 409; corruption/changed definition 503; explicit owned reset can recover. No automatic replay. All JSON responses no-store.
