# Webhook Lab

[Español](README.es.md) · [API](API.md)

A small dispatch workflow. Confirm product and quantity at node 10, destination warehouse and priority at node 20, and reach terminal 90. Its single subscription to `execkernel.node.terminal` emits the real RC2 webhook payload with the committed context. No terminal output or graph rule is declared.

The PHP application persists the SDK state before publishing its deferred event batch. The real SDK dispatcher/serializer/cURL transport performs one HTTP POST through a PHP-network-only Nginx listener to a fixed Node receiver. The receiver reads the raw JSON bytes, validates the bounded event and returns those bytes with HTTP 200. PHP stores the exact verified acknowledgement with the owned run. The receiver is stateless; this is not a durable delivery service or outbox.

A completed graph and a confirmed delivery are distinct. Failed or uncertain deliveries never roll back the completed graph and are not replayed by reads or a stale write. A process failure between commit and acknowledgement may leave an unconfirmed receipt; the demo does not promise exactly-once delivery. No arbitrary destination, personal data, external network call, or extra container. The session_id in the webhook is the public non-credential run handle. No private API token is transmitted.

The bilingual interface displays the real backend result, verified delivery receipt, source viewers and confirmed activity. The demo runs in the shared four-container Showcase environment with the pinned PHP SDK.
