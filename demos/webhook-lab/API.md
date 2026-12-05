# Webhook Lab API

Prefix `/webhook-lab/api/`. GET healthz, definition, source, workspace and run?lang=en|es. Run returns {"run":null} before start. Definition exposes actual fixed domain graph topology, bilingual labels/metadata, checksum and the one terminal webhook subscription. Source returns exact installed fixture JSON and canonical SDK FlowDSL; no arbitrary graph, path or plugin selection.

POST run/start: workspaceId, lang; idempotent for an existing owned run. POST run/choose: workspaceId, runId, revision, lang, edgeId, values (JSON object). Edge 101 accepts exactly product (monitor-27|keyboard|mouse) and quantity (integer 1..100). Edge 201 accepts exactly warehouse (valencia|madrid|barcelona) and priority (standard|urgent). POST run/reset: workspaceId, runId, revision, lang. Reset creates a new run, clears its receipt, does not send. No other fields. All writes require exact Origin, application/json <=4096 bytes; cookie ek_webhook_lab_v, Path /webhook-lab/, HttpOnly, SameSite Strict, TTL 3600, conditional Secure. A bounded independent SQLite volume owns snapshots and revisions. The SDK state and payload are real. Empty context at root is the SDK's empty array.

Run contains graphCode/graphRevision/definitionChecksum/lang, workspaceId/runId/revision, state (nodeId/isTerminal/history/context), payload (metadata/edges/outputs), and delivery:
- not_triggered: before terminal, attemptsObserved=0, request/httpStatus/receivedBody null.
- unconfirmed: terminal committed, no verified acknowledgement. attemptsObserved=null means no recorded transport observation; 1 means an attempt was observed. Never infer receipt from a prepared request or a timeout.
- received: attemptsObserved=1, request {method,url,contentType,body} with original SDK serialized body, httpStatus=200, receivedBody equals exact receiver acknowledgement bytes.
- rejected: one observed attempt and non-2xx HTTP status, no receivedBody. No automatic replay. Invalid echo/transport error remains unconfirmed.

The final state is saved before event publication; delivery observation is a separate conditional update tied to the same run/revision. Late acknowledgement cannot be attached to a replaced run. A crash or failed update may leave an unconfirmed terminal. Revision identifies the committed execution; delivery observation may become available with that same revision. Never interpret a pending delivery as a failed transition or send the transition again. Source body is displayed/copied as text, not executable markup.

The receiver is private POST http://showcase-webhook-http:8082/webhook/receive (Nginx bound to php-app, fixed internal Node route). No public access, cookies, credentials, query, redirects or user-selected target. Body limit 8192; receiver returns raw bytes only for the fixed expected event/context and valid JSON. One native SDK transport attempt, 3s timeout; no retry or claim of durable delivery.
