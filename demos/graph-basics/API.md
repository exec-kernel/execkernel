# local execution interface

Private Showcase BFF under /graph-basics/api, not the public ExecKernel API. All responses are JSON with no-store; the same-origin browser calls are backed by the embedded PHP RC2 SDK.

| Method | Path | Input | Result |
|---|---|---|---|
| GET | /healthz | none | app health, mode local |
| GET | /definition | none | SDK inspect nodes/edges/labels, root, graph code/revision/checksum |
| GET | /workspace | none | visitor workspaceId and expiresAt; scoped HttpOnly SameSite=Strict cookie |
| GET | /run | optional lang=en/es | current run or null, requires valid workspace |
| POST | /run/start | workspaceId, lang | new root run, or existing run (idempotent within same workspace) |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang | actual SDK result |
| POST | /run/reset | workspaceId, runId, revision, lang | fresh root run, new runId/revision |

All successes return 200. Run responses use {run: ...}; run contains workspaceId, runId (opaque public handle), revision (state hash, not graph version), graphCode, graphRevision, definitionChecksum, state (nodeId, isTerminal, history including actual nodes and edges), and payload (nodeId, localized title, type, actual SDK edges including availability and labels, outputs empty). Only currently reported outgoing edges are available; do not infer blocked status for absent edges. Terminal nodes have no output and no next edge.

All POSTs require matching Origin and application/json, max 4096 bytes, exact fields and integer edge IDs. No client-supplied graph, snapshot, context, engine session ID or file path. Scope ownership using cookie and workspace identity; stale state revision is 409, foreign/old run handle 404, unknown edge 400, real SDK wrong-origin edge 422 (EK-SEC-NAV-001), terminal 409. Invalid/expired workspace 409; no automatic mutation under a different identity. Unexpected errors or damaged snapshots fail closed (503). Explicit reset of an identified owned run is allowed even if its snapshot cannot be restored; it requires current handle/revision.

Persistence: independent SQLite volume, shared VisitorStore (3600s visitor TTL, bounded visitors), one run per visitor, FK cascade. SDK in-memory state hydrated via RC2 public serializer and committed with ownership and revision in a SQLite transaction. No remote side effects or distributed locking guarantees. Concurrent writes serialize; a stale write cannot overwrite a newer run. For an uncertain mutation, re-read the run and verify identity and actual history; do not replay choose/reset automatically. Start is idempotent with the same verified workspace. Locale reads do not change history or revision.
