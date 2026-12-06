# Booking Assistant — BFF contract

[Español](API.es.md) · [Design](DESIGN.md)

Routes relative to /booking/api. No-cache JSON, real RC2 JS SDK over private API, one case per workspace. Synthetic agenda: no real appointment, payment, personal data or inventory lock.

| Method | Route | Input | Response |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | existing cookie | app, workspaceId, expiresAt |
| GET | /services | — | timezone, services, policy |
| GET | /case | optional lang=en/es | {case,recovery,serverNow} |
| POST | /case | {serviceId,lang} | 201 {case,recovery,serverNow} |
| POST | /case/next | {caseId,revision,edgeId,lang,slotId?} | {case,recovery,serverNow} |
| GET | /inspection | optional lang=en/es | graph, provenance, recovery, serverNow; state/payload when available |
| POST | /workspace/reset | empty or {acknowledgeUnknown?:boolean} | new workspace and cookie on completion |

Preparation UI may send sample=root to /inspection; returns actual Booking graph, not smoke graph or invented sample session. No flow/sessionId or terminal sample.

Opaque ek_booking_assistant_v cookie, Path=/booking/, HttpOnly, SameSite Strict, Secure when configured. Exact Origin for POST; strict JSON field allowlists. Fixture service/slot IDs, 32-hex case handle and 64-hex revision. No browser-supplied date, epoch, clock, facts, context, graphCode, sessionId or snapshot. Ownership by workspace, handle and graph. Never expose engine ID or credential.

## DTOs

/services: UTC, three services with id, bilingual name/description, duration_minutes; informative policy {minimumLeadSeconds:86400,windowSeconds:120}, not a frontend predicate.

CaseView: caseId, revision, graphCode, service, createdAt (remote created_at, Unix seconds), agenda {timezone,anchorDate,slots:[{id,dayOffset,date,timeUtc,startEpoch,offered}]}, state {nodeId,isTerminal,graphVersion,context,history:{nodes,edges}}, actual projected node/terminal payload (id/from/to/label/labels/availability/enabled/disabledReason or outputs). Flat context allowlist: service_code, slot_id, slot_start_epoch, slot_service_available, lead_seconds, slot_reselected. offered is synthetic fixture service availability, not engine edge availability. UTC ISO dates, anchorDate fixed from remote creation, twelve D0–D3 slots; startEpoch in Unix seconds. No anchor change on restore. serverNow outside case is BFF clock observation, not engine evaluation timestamp. Opaque SHA-256 revision hashes handle and canonical full remote state, not language, time-dependent payload or serverNow.

slotId required only for 101/301. BFF resolves catalog facts and computes lead_seconds = startEpoch - current server time for the explicit candidate attempt via selectEdge. For 201/401 update only committed slot lead, no alternate slot. Engine evaluates threshold, roster, age and navigation; BFF checks identity/integrity, not duplicate approval predicates. No remote preview: candidate edges 101/301 may be blocked on committed facts until the explicit candidate attempt. Committed lead can become stale; previous payload does not prove confirmation eligibility. 202 preserves old selection, not an inventory hold. Cancel/close/202 no context patch. Confirm does not reserve inventory. Terminal immutable.

Real API session_age: through 120 seconds inclusive; from 121 explicit expired close is available. Reads can change availability at the same revision and node. UI reads real state, no automatic advancement, renewal or locally evaluated edge eligibility. Separate candidate from committed facts. EK-SEC-NAV-002 is generic; do not assert which particular rule failed without evidence.

## Persistence and recovery

Booking SQLite: visitors/owned_sessions, booking_cases with service_id, phase, confirmed_revision and intent; unique owner case, booking_unknown_starts counter. Single Node runtime serializes operations, bounded admission 2s, remote request timeout 2.5s, no SQL transaction across I/O. Workspace TTL 3600s separate from API TTL 3600s in common Compose. Opportunistic cleanup of at most one expired mapping per open/start. No distributed lock or global GC claim.

- Start: durable intent/handle before SDK, persist returned ID immediately. Lost response before known ID => start_uncertain, no retry or correlation lookup. Reset requires explicit possible orphan acknowledgement. Persistent budget of 20 pending/abandoned uncertain starts per volume.
- Next: fresh restore and revision validation; durable intent includes requested edge, actual payload destination, exact prior history, expected candidate context and createdAt. Confirm ambiguous progress only with same ID/creation, exact history plus expected edge/target and exact context; never recompute lead for the earlier operation. Unexpected progress or absent session => case_reconciliation_required. Same revision even if temporal availability changed => transition_uncertain, block further transitions until reconciliation/reset. Contractual rejection with unchanged restored state => 422 and active. No automatic retry.
- Delete: mark deleting before destroy, preserve ownership/mapping on failure; explicit reset retries idempotent destroy. Rotate cookie only after confirmation or explicit unknown-ID abandonment. Never infer success or silently recreate a missing session.

GET {case:null,recovery:null} means no authorized case (including expired workspace); known mapping with missing remote session or failed read => case_reconciliation_required, not expired terminal or unstarted. start_uncertain/delete_uncertain return null case; transition_uncertain returns actual prior view with current availability, not authorization to mutate. Inspector read-only graph-only when no projectable session, with explicit recovery. JSON errors {error,ekCode?}: 400 invalid fields/language/ID/edge/slot, 403 origin_required, 404 service_not_found/slot_not_found/case_not_found, 409 workspace_required/case_exists/start_uncertain/stale_revision/case_terminal/transition_uncertain/delete_uncertain, 415 json_required, 422 transition_rejected with engine code, 503 workspace_busy/workspace_unavailable/start_uncertain/start_capacity_reached/case_reconciliation_required. C must read to reconcile and keep browser intent interlock, not retry writes.

## Tests

check-prep.sh runs actual graph tests, test-only transport fault injection, exact lead boundary with controlled BFF observation (not engine clock), real-time booking expiry, HTTP Playwright and case/agenda persistence through restart. check-booking-ttl.sh checks actual short API storage TTL only in a separate disposable Compose project; common test suite and production configuration remain unchanged. No public fault/clock switches. The interface provides the agenda, informational timer, recovery and inspector.
