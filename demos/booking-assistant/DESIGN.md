# Booking Assistant — functional design

[Español](DESIGN.es.md)

## Product and boundary

**Milepost Motorworks** (proposed fictional brand): workshop appointment assistant with service selection, four-day calendar, time slots, review, confirmation, resume and preterminal cancellation. No real workshop or booking, personal details, vehicle registration, payment, inventory exclusion, notification or cross-visitor capacity guarantee. Two independent sessions can choose the same synthetic slot. A confirmed terminal cannot be modified/cancelled; reset starts another simulation.

React → Fastify booking BFF → installed real RC2 JS/TS SDK → private API. Exactly four Showcase containers; no new services or dependencies. Engine owns transitions and outcomes. App supplies catalog facts, server time for lead-time arithmetic and business persistence. No remote preview/replay, adjustable remote clock or new engine features.

## Fictional agenda and policy

fixtures/agenda.v1.json: three bilingual services, informative duration (not a capacity calculation): oil & filter 45 min, vehicle inspection 60 min (not official roadworthiness test), fault diagnostics 90 min. Visitor chooses service and explicitly starts one case per workspace; service then immutable.

Calendar anchored to UTC date of remote session created_at, D0–D3 at 09:00, 11:00, 15:00 UTC. Materialize from fixed day offsets and times, not browser-supplied dates or a new date per restore. Clearly label UTC. D0 always offers insufficient-notice examples (possibly past); D2/D3 include alternatives more than 24 h ahead at start. available_services is a synthetic agenda fact independent of time; D2-1100 offers no service, D3-1500 excludes oil service, for example. Duration is informative. No inventory changes on confirmation.

Minimum **24 h (86,400 seconds) inclusive** when selecting and confirming. BFF derives lead_seconds = slot_start_epoch - floor(Date.now()/1000) for each authorized attempt; engine compares the number, no BFF eligibility boolean. Slot must offer selected service per fixture. No remote candidate preview: pick a card and explicitly ask engine to check it, even for a demonstration of rejection. Synthetic roster availability is not engine edge availability.

Real session_age confirmation window **120 s inclusive from creation**, explicit expired close from 121 s. Not renewed by slot change, refresh, language or restore; not a capacity hold. Preterminal cancellation always possible, including after window elapsed. Time does not auto-advance the node; SDK restore/next re-evaluates availability. On expiry close expired or cancel. Confirmed terminal stays terminal. API store TTL (3600 s common Compose) and workspace TTL are separate; missing session is not expired terminal.

## Real graph

graphs/booking-assistant.v1.json, code booking-assistant, ID62005, revision 1.0.0, DSL/schema1.0, strict EN/ES. Seven nodes, thirteen edges, three terminals. Flat context: immutable service_code, slot_id, slot_start_epoch, slot_service_available, lead_seconds, slot_reselected. Initial slot id empty, epoch0, available false, lead -1, reselected false. Only BFF resolves facts.

| Node | Edges and destinations |
|---|---|
| 10 Select | 101 valid candidate →20; 102 cancel →92; 103 close expired →91 |
| 20 Review | 201 confirm →90; 202 choose again →30; 203 cancel →92; 204 close expired →91 |
| 30 Reselect | 301 revised candidate →40; 302 cancel →92; 303 close expired →91 |
| 40 Revised review | 401 confirm →90; 402 cancel →92; 403 close expired →91 |
| 90 / 91 / 92 | Confirmed / expired / cancelled |

101/301 candidate, 201/401 updated lead from committed slot; context_value for nonempty slot, positive epoch, service offered, lead >=86400 and session_age max120. 301/401 require slot_reselected=true, set only at 301. 202 leaves previous committed selection as context, not held inventory. Explicit candidate required on reselection (same slot allowed); no further change from 40. Selection/confirmation/202 all age-limited; 103/204/303/403 session_age min121. No external counter, artificial Cycle Breaker or parallel edges. Bilingual terminal outputs.

Confirmation payload uses committed lead_seconds, which can become stale. At confirm, BFF recomputes factual lead and resolves authorized fixture; selectEdge checks actual engine conditions. Never infer eligibility from old payload; on rejection restore unchanged state and report contractual code, no unsupported specific reason. UI countdown based on created_at/server observation is informational, never an independent edge gate. Refresh on expiry/focus and explicit read, no auto-advance or implicit renewal. Same revision can have different time-based availability; do not claim revision pins clock. Exact lead boundary tests use trusted numeric test facts, not a fake API clock. session_age expiry is tested with real elapsed time and SDK availability.

## Visual identity

Modern fictional workshop agenda, ivory/sand surfaces, deep ink and burnt copper/orange accent, service typography and tabular times. Header Milepost Motorworks / Service appointments, Simulation, language and Showcase link. Compact service cards, four-date horizontal calendar and slot grid, chosen-time detail; review summary of service/day/UTC time/duration/booking status and informative window. Stage/history derived from engine. See Spanish design for desktop wireframe (illustrative dates). Mobile one-column service/date/slots/summary, accessible keyboard/focus, no oversized month grid. Distinguish synthetic roster, candidate and committed state. Lazy shared inspector with real graph/payload/history and authorized context, no fabricated diagnostics/preview/replay.

## Proposed B contract

GET /booking/api/healthz, /workspace, /services, /case?lang=, /inspection?lang=; POST /case (serviceId,lang), /case/next (caseId,revision,edgeId,lang,slotId only 101/301), /workspace/reset. Materialized agenda accompanies case, service catalog before start; never create a session implicitly. Static fixture ID and anchored day from actual created_at; recompute factual lead on selection/reselection/confirmation. No client epoch/date/clock/facts/sessionId/graphCode/snapshot. Confirm updates only factual lead of committed slot; 202/cancel/close no updates. Opaque revision of full confirmed remote state, not time-dependent availability; fresh restore before mutation, engine evaluates current clock. Expose real SDK createdAt and serverNow observation, not invented evaluation timestamp.

Existing booking SQLite, workspace/handle ownership, one session, durable intent and phase, exact Origin, HttpOnly/SameSite Strict cookie, strict input allowlists. Persist returned remote ID immediately. Unknown start: no retry, bounded 20 uncertain starts, explicit ack of possible orphan. Next reconciliation checks same ID, exact history/edge/target and intended candidate (never recompute previous operation's lead); unchanged state stays uncertain until read confirmation/reset. Uncertain destroy retains ownership, explicit idempotent reset retry. Separate workspace/API TTL, missing remote session fails closed, no implicit recreation. One Node runtime, bounded admission/timeout, no SQL transaction across I/O or distributed guarantee. B tests transport loss, recovery, persistence/restart, expiry and isolation; C UI; D polish/QA.

## Checks

Reproducible scenarios and validation commands are maintained in [QA.md](QA.md).
