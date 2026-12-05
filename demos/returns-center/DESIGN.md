# Returns Center — functional design

[Español](DESIGN.es.md)

Returns Center is a fictional ecommerce portal consuming the installed local PHP SDK (RC2). It demonstrates contextual and time-based graph decisions, candidate preview, negative transitions, terminal outputs, and persistence. No real refund, shipment, inventory reservation, repair appointment, legal entitlement, or human approval is promised. Manual review is a simulated terminal referral.

## Fixtures and policy

Six delivered synthetic orders, seven single-quantity lines, EUR minor-unit prices, EN/ES product labels. The server-owned simulation clock is **2026-11-20T12:00:00Z**, explicitly displayed. The fixed clock keeps examples reproducible and is distinct from real workspace expiration and cleanup. The server resolves delivered_at (UTC Unix seconds) and four Boolean facts (ordinary_returnable, replacement_available, repair_supported, exception_available) from fixtures/orders.v1.json. Browser may select only an order, its line and reason (changed_mind or defective); no arbitrary graph, context, dates, prices, IDs or snapshots.

graphs/returns-center.v1.json (graph 62002, revision 1.0.0, strict validation) is the policy authority. Ordinary returns are allowed within 30 days inclusive if permitted, with refund request or stock-dependent replacement; late ordinary returns can request manual exception review if enabled, otherwise rejection. Ordinary exclusions do not suppress defect reporting. Defect reports within 90 days inclusive offer stock-dependent replacement, supported repair and manual review. Late defects go to manual review. Time conditions compare context[delivered_at] with engine time: younger_than 2592001 / older_than 2592000, and younger_than 7776001 / older_than 7776000, so integer-second boundaries are exhaustive. No duplicate eligibility predicates in app or browser.

## Flow

10 reason preview -> 20 ordinary assessment or 30 defect assessment.
20 -> 40 eligible resolutions, 50 late, or 95 restricted.
30 -> 60 defect resolutions or 70 late issue.
40 -> 90 refund request or 91 replacement; 50 -> 93 review or 95 ineligible; 60 -> 91 replacement, 92 repair, 93 review; 70 -> 93 review. 12 nodes, 15 edges, 5 terminals. User confirms actual available edge; no invented navigation, no post-terminal mutation. Blocked actions remain visibly blocked, using returned reason only if present. Reason candidate is previewed without committing, then sent with confirmed reason edge.

## UI

Distinct warm ecommerce appearance: ivory background, pine accents, white product cards and original item SVGs, generous spacing, own typographic hierarchy. Header includes language, Showcase return and simulation date. Order picker with line selection; one active case per anonymous workspace, explicit resume/result on reload. Request layout has stage content and product/order summary to the right, stacked on mobile. Reason cards, engine-driven options, terminal receipt. Inspector is optional and read-only; no generic business layout and no shared PreparationApp in final UI. Changing reason after confirmation or selecting a different order requires an explicit new simulation/reset. See the Spanish design for the conceptual wireframe and detailed route/gate table.

## Backend contract

The implemented endpoints, payloads and recovery rules are documented in [API.md](API.md).

## Checks

Reproducible scenarios and validation commands are maintained in [QA.md](QA.md).
