# local execution boundary

Private Showcase BFF at /labels-metadata/api; not the public engine API. The pinned PHP SDK and strict local loader use a single fixed graph, labels-metadata, ID 62102, graph version 1.0.0. Independent SQLite volume and cookie ek_labels_metadata_v, HttpOnly, SameSite=Strict, Path=/labels-metadata/, optional Secure, visitor TTL 3600s. Same ownership, transaction and recovery pattern as B01; no shared visitor identity across demos.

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

Definition returns graphCode, graphRevision, checksum, rootNodeId, nodes, edges, labels and metadata. Nodes, edges and labels are RC2 SDK inspect data. The SDK inspection DTO has no node metadata: the additional metadata rows are an explicitly read-only projection of the same validated domain graph (nodeId, lang, title, subtitle, description, extras). Both language variants are present. Do not present definition rows as historical payload observations.

Source returns graphCode, graphRevision, checksum, exact JSON file text and canonical exporter DSL text. No user-selected graph or filesystem path.

Run responses contain run: null or a verified projection: workspaceId, opaque runId, revision, graphCode, graphRevision, definitionChecksum, effective lang from SDK, state (nodeId, isTerminal, full SDK history including overflow_policy, context empty), payload (nodeId, type, title, subtitle, description, extras, actual SDK edges including availability and resolved labels, outputs empty). The current payload comes from the SDK, not reconstructed from the definition. Edge labels contain text, description and extras.

GET run is a locale projection and does not persist a change; start is idempotent for an owned workspace. New run starts at root. Reset atomically replaces that run only. POST requires exact matching Origin, application/json, allowlisted fields, integer edgeId, bounded body, valid workspace/run/revision. No editable metadata, context, graph, code or internal engine session ID.

Reject stale revision 409, foreign/old run 404, invalid fields/language/edge 400, real SDK wrong-origin edge 422, terminal choice 409, invalid/expired workspace 409. Corrupted or changed definitions fail closed (503); explicit reset with current owned identity can recover. No automatic retry of uncertain mutations; read and compare identity/history. Concurrent changes from another tab must not be misrepresented as a pure locale update. All JSON responses no-store.
