# local fixed-extension boundary

Private BFF /custom-rules/api; PHP SDK; strict graph custom-rules ID 62105, version 1.0.0. Independent SQLite volume custom-rules-state and cookie ek_custom_rules_v (HttpOnly, SameSite=Strict, Path=/custom-rules/, optional Secure, visitor TTL 3600s). One run per visitor. State digest binds the exact graph JSON, handler source and registration source. Extension checksum identifies the two installed source strings, separately from the graph checksum.

| Method | Path | Input |
|---|---|---|
| GET | /healthz | None |
| GET | /definition | None |
| GET | /source | None |
| GET | /workspace | None |
| GET | /run | Optional lang=en/es |
| POST | /run/start | workspaceId, lang |
| POST | /run/preview | workspaceId, runId, revision, lang, candidate |
| POST | /run/trial | workspaceId, runId, revision, lang, candidate |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang, candidate |
| POST | /run/reset | workspaceId, runId, revision, lang |

Candidate: exactly a JSON object with quantity integer 1..24, no coercion or extra keys. No visitor code/handler/args/graph/debug selectors. Origin and ownership checked, bounded JSON, all responses no-store.

Definition: graph identity, checksum, extensionChecksum, actual SDK inspect nodes/edges/labels, read-only metadata/conditions projection from the loaded graph, initialContext and fixed extension descriptor. Source: exact installed JSON, canonical FlowDSL, handler and registration source, with identity/checksums. No arbitrary file selector. Run: actual SDK state and payload, graphCode/graphRevision/definitionChecksum/extensionChecksum, opaque workspace/run/revision, effective lang. Root committed context quantity=1; terminal committed candidate. Outputs empty.

Preview: genuine getPayload(contextUpdates) on verified owned snapshot, read-only semantics, POST for structured candidate. Envelope includes graph/extension identity, run/revision/lang, node/history, confirmedContext, candidateContext, provenance=candidate-preview, actual edges and observations. Available/blocked/pending preserved exactly. Pending allowed=null, SDK enabled=true does not mean custom rule passed. On edge 103 for quantity >=6, actual traces are context_value/pass then custom_rule/pending, pendingReason=evaluation_deferred. Below six the first condition fails and the custom trace is omitted. The diagnostic of a built-in failure contains only the observed operands. Never infer custom rule pass/fail from preview.

Trial: explicit SDK navigate of edge 103 on a disposable in-memory store restored from the verified owned run. Same identity envelope and context/history of the confirmed root, provenance=isolated-trial-navigation, edgeId=103, outcome=accepted or rejected. Accepted includes observed nodeId/context/history of the discarded navigation, rejection=null. Rejected includes observed=null and real rejection ekCode, rule, reason, blockedEkCode and strictly allowlisted details from SDK exception. Only EK-SEC-NAV-002 with expected context_value_failed or custom_rule_failed and unchanged temporary state qualifies as rejection. Unexpected driver/runtime results fail closed (503); no invented Boolean result. No persisted trial or history; never claim the actual run reached trial terminal. Recheck owned snapshot after evaluation. No code sent by client, no arbitrary trial edge. The UI must scope both observations by graph/extension, run/revision, lang and exact candidate, ignore late responses, retain pending preview even after trial. This fixed pure handler may be tried; do not generalize trial navigation to arbitrary plugins/effects.

Choose: actual SDK navigation independently re-evaluates submitted candidate under current revision. On successful transition, snapshot and context committed atomically. Trial result is not permission or authorization token. Rejected navigation 422 transition_rejected EK-SEC-NAV-002 leaves state unchanged; uncertain outcome requires explicit read/reconciliation, not replay. Reset creates a new run with initial quantity.

Fixed registration uses actual FiberTimeoutDriver, trusted/cooperative only, no untrusted code or strong sandbox guarantee. Real monotonic stopwatch and driver timeout; the additional engine timing threshold is configurable; no disabled budget or fabricated timing. Source handler is simple bounded arithmetic; all arguments and context shape enforced by the application.

The fixed driver dependencies are loaded during runtime configuration, before any evaluation. This does not execute or cache handler results or alter the stopwatch/budget.

The preparation Showcase PHP-FPM command sets pcre.jit=0 to avoid cold regex JIT compilation overhead. PCRE matching and all driver validation remain enabled. This is a demo-runtime configuration, not a change to the library, CLI, global PHP configuration, or the real rule budget.
