# Technical Support Assistant — BFF contract

[Español](API.es.md) · [Design](DESIGN.md)

Paths relative to /support/api. JSON, Cache-Control: no-store. All observations and outcomes are simulated. React calls this BFF, never the engine directly.

| Method | Route | Input | Successful response |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie if present | app, workspaceId, expiresAt; sets cookie if needed |
| GET | /scenarios | — | scenarios with id, name and description (EN/ES) |
| GET | /case | optional lang=en/es | {case: CaseView or null, recovery} |
| POST | /case | scenarioId, lang | 201 {case: CaseView, recovery:null} |
| POST | /case/next | caseId, revision, edgeId, lang | {case: CaseView, recovery:null} |
| GET | /inspection | optional lang=en/es | mode, graphCode, graph, recovery, provenance; state and payload if available |
| POST | /workspace/reset | empty or {}; acknowledgeUnknown?: boolean | new workspace and cookie |

Open a workspace before starting. All POSTs require exact Origin. Business POSTs accept only the listed JSON object fields. No client facts, context, graph, engine ID or session snapshots. Cookie path /support/, HttpOnly, SameSite Strict, Secure when configured. Case handle is not a credential: ownership is checked against the current valid cookie.

CaseView: caseId (32 lowercase hex), revision (64 lowercase hex, hash of canonical full remote state salted with handle), graphCode, scenario {id,name,description}, state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, payload (type,nodeId,title,subtitle,description; edges with id/from/to/label/labels/availability/enabled/disabledReason, or terminal outputs with type/label/content/lang). Unreported fields remain absent. Browser sends only real edge IDs; engine decides eligibility, including Cycle Breaker. Requested locale is applied through SDK restore, including after next (RC2 next uses the start language). No remote candidate preview or replay route.

## Recovery

SQLite in the existing app volume holds visitor mapping and durable operation intent. One case per workspace. Single Node process, app-wide operation serialization with two-second admission wait; no SQL transaction spans remote I/O. Fetch uses four-second timeout, no automatic retry. Not a distributed lock.

- Before start: persist a local handle and starting intent. RC2 allocates remote ID and has no idempotency key or lookup by correlation. Persist received ID immediately, before projection. If lost before known, GET case returns case:null, recovery:start_uncertain. No automatic retry. Explicit reset requires acknowledgeUnknown:true; an unidentified remote session may remain. The durable count of abandoned and unresolved starts is capped at 20 for this private app volume. At capacity start fails closed (503 start_capacity_reached); maintenance requires reviewing the isolated API and application state, not blindly clearing the counter. TTL does not guarantee global orphan collection.
- Before next: persist advancing intent and expected revision. After ambiguous failure restore the known ID. Changed revision confirms progress; an unchanged revision does not prove a delayed operation will never commit. Return recovery:transition_uncertain with last confirmed read, disallow further mutations except explicit reset. A known RC2 rule/cycle/edge rejection and unchanged restored state returns 422 with actual ekCode. No blind retries.
- Before destroy: persist deleting intent; retain mapping until SDK destroy acknowledges deletion. Uncertain delete gives case:null, recovery:delete_uncertain. Explicit reset can repeat the idempotent deletion, never a transition. Missing/unavailable remote state gives 503, does not create new authority.
- Expired workspace never authorizes mutation. Opportunistic cleanup on workspace open/start attempts one expired mapping per operation; failures retain ownership and may require maintenance. Separate real one-hour workspace TTL and API TTL.

Errors: 400 validation; 403 origin_required; 404 scenario_not_found/case_not_found; 409 workspace_required/case_exists/start_uncertain/stale_revision/case_terminal/transition_uncertain/delete_uncertain; 415 json_required; 422 transition_rejected (EK-SEC-NAV-002, EK-SEC-CYC-001 or EK-SEC-NAV-001 only on confirmed unchanged state); 503 workspace_busy/workspace_unavailable/case_reconciliation_required/start_uncertain/start_capacity_reached. Actual SDK code when available, no internal exception text or ID. GET case reconciles known state; never replay a mutation automatically.

## Verification

The common check-prep.sh suite exercises real RC2 SDK over the internal listener, HTTP BFF, Cycle Breaker, language, concurrent requests, ownership/reset, restart persistence and isolated fault injection of real transport responses. No production fault routes or clock override. The Northline frontend consumes the contract above. Its history uses actual graph labels and committed edges; unknown recovery states disable new actions until explicit recovery. Browser-side transport uncertainty is tracked separately from server recovery.
