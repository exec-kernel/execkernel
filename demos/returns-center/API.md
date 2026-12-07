# Returns Center — backend contract

[Español](API.es.md) · [Design](DESIGN.md)

Paths relative to /returns/api. JSON responses, Cache-Control: no-store. This is a fictional shop simulation.

| Method | Path | Input | Successful response |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie if present | app, workspaceId, expiresAt; sets cookie if needed |
| GET | /orders | — | simulationClock, currency, orders |
| GET | /case | optional lang=en/es | {case: CaseView or null} |
| POST | /case | orderId, itemId, lang | 201 {case: CaseView} |
| POST | /case/preview | caseId, revision, reason, lang | {caseId, revision, candidate, provenance, payload} |
| POST | /case/next | caseId, revision, edgeId, lang; reason only at node 10 | {case: CaseView} |
| GET | /inspection | optional lang=en/es | mode, graphCode, provenance, graph; state/payload if case exists |
| POST | /workspace/reset | empty or {} | new workspace; rotates cookie |

Call GET /workspace before starting a case. Every POST requires matching Origin. Business POSTs require application/json object bodies and only the stated fields. Reset also accepts an empty body. Cookie HttpOnly, SameSite=Strict, path /returns/, Secure when configured. A case handle does not grant authority: the valid workspace cookie must own it. Mutations never implicitly create a new workspace on expiration.

CaseView: caseId (32 lowercase hex), revision (64 lowercase hex, state precondition, NOT graph revision), graphCode, simulationClock, currency, order {id,deliveredAt}, item {id,name:{en,es},sku,price_minor,quantity,artwork}, state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, payload. Payload contains type, nodeId, title, subtitle, description; node edges id/from/to/labels/availability/enabled/disabled_reason when reported, or terminal outputs. Use real engine availability and edge IDs. Preview only at node 10; reason changed_mind/defective. Candidate is not persisted. Language switch leaves revision unchanged. Inspection returns sdk-inspect with no case and active-session with committed state (also terminal); never a candidate masquerading as persisted state.

Errors: 400 validation, 403 origin_required, 404 case_not_found/order_item_not_found, 409 workspace_required/case_exists/stale_revision/case_terminal/preview_not_available, 415 json_required, 422 transition_rejected (actual EK-SEC-NAV-002 and verified unchanged state), 503 workspace_busy/workspace_unavailable/case_reconciliation_required. Actual SDK code appears as ekCode, without internal exception details. For stale/ambiguous outcomes GET /case; no blind mutation retry.

## Persistence

Two-second bounded application-wide flock on existing volume serializes Returns operations across the two PHP-FPM workers. SDK FilesystemSessionStore plus SQLite visitor mapping and metadata, one case per owner. Before start, commit preassigned internal session ID and durable starting intent. After uncertainty read actual store: recover committed state or remove confirmed absent intent. Mark deletion before destroy; remove mapping only after absence confirmed. Missing active state fails closed until reset. Revision hashes stored state with case handle as salt. No cross-store atomicity or distributed lock claim.

Real workspace lifetime one hour, separate from fixed simulation clock. Cleanup opportunistically at workspace open/start/reset: up to eight expired cases and 32 empty visitors per pass, plus shared VisitorStore empty-visitor pruning. Failed deletion preserves ownership for retry; persistent failures can retain resources and require maintenance. No extra scheduler/container or external effect.

## Checks

From demos run SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout after release preparation. Includes graph and fault-injection tests (test clock only, no HTTP override), actual HTTP and concurrent requests, ownership and restart persistence. The ecommerce interface and its inspector consume the real backend and display the committed session.
