# Milepost Motorworks — frontend

[Español](UI.es.md) · [Design](DESIGN.md) · [BFF contract](API.md)

## Interface

Independent React/TypeScript app at /booking/, workshop identity (ivory, copper, dark ink), three-service picker, horizontal four-day calendar, three time slots per day and appointment summary ticket. Responsive single column, native controls, stage focus and shared Radix confirmations. EN/ES with Showcase preference. Loading, choosing a service or changing language does not create a booking; start explicitly.

Catalog and dates come from BFF; visible UTC times anchored to remote createdAt. offered means only synthetic service roster availability. Choosing a slot does not write. The check button explicitly attempts candidate edge 101/301 and shows actual rejection if invalid; unavailable slots remain selectable for demonstrating rejection. No remote preview or duplicated eligibility logic. Summary displays the committed slot, including the previous slot during reselection until the new candidate is accepted. Ordinary actions (confirm, change, cancel, expired close) derive from actual payload; blocked actions cannot be sent from UI. Preterminal cancellation requires confirmation. Real SDK terminal outputs, no real booking, payment or inventory hold.

## Time and recovery

Informational countdown uses observed serverNow, createdAt and monotonic browser time, including the last second of the inclusive window. At the boundary request up to three spaced reads if the engine has not confirmed expiry, never a mutation. Display is capped at 02:00; the inclusive rule remains unchanged. Also read on regained focus/visibility (bounded, no workspace renewal). Only show elapsed window when engine reports an available expired-close edge. This is distinct from expired terminal: closing or cancellation requires explicit action. No browser eligibility or lead rule. Backend recomputes lead_seconds at confirmation; EK-SEC-NAV-002 is generic and does not identify a specific failing rule.

api.ts validates DTOs, UTC date/epoch, graph, context and history coherence. useBooking.ts serializes operations; locks unverified or stale-language states. sessionStorage holds tab-level start/next/reset intent, public workspace ID, and prior fingerprint/history/edge/target/expected slot for next; no secret, engine ID or remote snapshot. If storage fails, do not send. Read after uncertain response, never replay start/next. Confirm next only from verified BFF response with same case/creation/service, changed revision, exact prior history plus intended edge/target and expected slot. Same revision, even with time-dependent availability change, does not settle a pending transition. Generic reconciliation failure retains intent. Empty case is not a reset acknowledgement. Explicit reset requires unknown-start acknowledgement when relevant, and confirmed changed workspace before unlocking; read to reconcile, never automatic mutation retry. Explicit workspace renewal, no silent new booking. Tab-level guard, not authorization or distributed lock.

Shared lazy read-only inspector consumes /booking/api/inspection with real graph-only or authorized active state, context, edges, history and outputs. Refresh on new state observation, including same revision with elapsed time. Ticket history uses actual IDs and graph labels; fall back to IDs when labels cannot be read. No invented events, rule evaluations or diagnostics.

## C verification

Vitest covers DTO/year boundary, candidate separation, expiry from payload, exact reconciliation and uncertain reset. Playwright booking-ui.spec.ts covers calendar and confirmation, real lead/roster rejection without mutation, reselection and language/reload, lost response and reload interlock, ambiguous start/reset, mobile/keyboard and real elapsed expiry without automatic navigation. Tests use the actual four-container RC2 stack and honor real rate limits.
