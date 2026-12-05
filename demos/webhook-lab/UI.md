# Webhook Lab interface

[Español](UI.es.md)

The local PHP SDK is the source of the graph, localized input metadata, payload, committed context and observed delivery. The two forms use the declared select options and integer range, with empty drafts until explicitly confirmed. The shared graph shows only verified state and edges. A terminal confirms the dispatch details, not necessarily delivery.

The receiver panel shows the fixed private endpoint, terminal event, observed attempt count and HTTP status. Only a verified HTTP 200 acknowledgement with exactly matching body is labelled received. The default readable JSON is a formatting-only projection of the original receipt; the Raw tab and Copy original JSON preserve the exact body. A rejected or unconfirmed observed request is labelled request evidence, never received. No receiver contact is made from the browser; it reads the application API. Check receipt performs a read, not a resend. A durable unconfirmed placeholder can acquire a recorded observation at the same state revision.

Mutations are revision-bound and journaled in sessionStorage before sending. Ambiguous results require an explicit read; same node with different values requires explicit adoption, and inconsistent same-revision evidence fails closed. Reset is explicitly confirmed and clears only this run and its receipt, without undoing delivery. Reads, language changes and reload never replay mutations. No arbitrary destination, live effects outside the demo, or new dependency. The demo is available at /webhook-lab/ and in the advanced catalogue.


## Didactic activity and source

The reverse chronological activity is a reconstruction of verified SDK nodes/edges and committed context, with a separate delivery observation only when an attempt was recorded. No callback trace, visit timestamp or receipt time is invented. An unobserved terminal has five path entries, not a fictional send; an observed rejection or unconfirmed attempt is labelled accordingly. Locale and read operations do not create events. The history is unavailable while execution reconciliation is unresolved.

Graph JSON is the exact served fixture checked against the build reference and the verified definition. FlowDSL is returned by the RC2 exporter and verified against source envelope identity and the known graph/subscription; it is not regenerated or parsed independently by the browser. The implementation viewer includes the three fixed reviewed files from the same build inputs (Delivery.php, WebhookLabService.php and receive.cjs). No new source endpoint or arbitrary file access. JavaScript/PHP/JSON/FlowDSL are highlighted and copied exactly. The advanced catalogue identifies this demo as Webhooks · Webhook Lab.
