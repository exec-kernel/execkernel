# QR Pass API

Prefix /qr-pass/api/. GET healthz, definition, source, workspace and run?lang=en|es. Run returns {"run":null} before start. Definition returns actual graph topology, metadata, checksum, extensionChecksum, declared extension identity, fixed outputPath and trusted outputOrigin. Source returns exact installed fixture JSON, canonical SDK FlowDSL (no declared terminal output) and the five fixed manifest/extension files, with no arbitrary file selector.

POST run/start {workspaceId,lang}; idempotent for existing owned run. POST run/choose {workspaceId,runId,revision,lang,edgeId,values:{name}}; only edge 101 and exactly one name. POST run/reset {workspaceId,runId,revision,lang}; new run, empty context/output. Reject unknown fields and selectors, require exact Origin, JSON object <=4096 bytes. Cookie ek_qr_pass_v; Path /qr-pass/; HttpOnly; SameSite Strict; TTL 3600; conditional Secure. Independent SQLite snapshot, ownership/revision and definition/extension/origin provenance. State contains nodeId/isTerminal/history/context; root context [] is native SDK empty context. Output list [] at root.

At terminal the actual registered SDK hook returns exactly one output:
```json
{"node_id":90,"type":"qr-pass","url":"http://127.0.0.1:4330/qr-pass/pass/%C3%81lvaro","label":"Open pass","open_behavior":"new_tab","lang":"en","content":"Álvaro"}
```
Example only; origin is server configuration, name comes from committed state. No QR image or extras mutation. Registration validates the complete bounded output. Terminal snapshot is committed before deferred events are published; pure hook and no listener or external effects. Reads rebuild presentation, do not change state/revision; locale changes label/lang, not URL or name. A changed graph, extension or origin fails closed on resume; explicit revision-bound reset creates a new run.

GET/HEAD /qr-pass/pass/<canonical percent-encoded name>: welcome in EN/ES, no query, extra slash, noncanonical alias or double decode. No cookie, session or database operation; URL not a credential and remains a demonstration page after reset. HTTP no-store, no-referrer, noindex; no external resources. Invalid destination 404 (malformed HTTP may be rejected earlier by Nginx with 400); other methods 405. Configure SHOWCASE_QR_ORIGIN for reachable deployment. Default loopback is not a mobile-accessible endpoint. Direct UI at /qr-pass/ and A04 catalogue entry.
