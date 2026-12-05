# local execution boundary

Private Showcase BFF at /context-conditions/api, not the public engine API. Pinned PHP SDK RC2; strict graph context-conditions, ID 62104, version 1.0.0. Separate SQLite volume context-conditions-state; cookie ek_context_conditions_v, HttpOnly, SameSite=Strict, Path=/context-conditions/, optional Secure; visitor TTL 3600s. One run per visitor.

| Method | Path | Input |
|---|---|---|
| GET | /healthz | None |
| GET | /definition | None |
| GET | /source | None |
| GET | /workspace | None |
| GET | /run | Optional lang=en/es |
| POST | /run/start | workspaceId, lang |
| POST | /run/preview | workspaceId, runId, revision, lang, candidate |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang, candidate |
| POST | /run/reset | workspaceId, runId, revision, lang |

Definition: graphCode, graphRevision, checksum, rootNodeId, actual SDK inspect nodes/edges/labels, metadata and conditions (explicit read-only projections of the same strictly loaded graph; conditions in evaluation order), initialContext. Each condition has edgeId, rule, params and optional version from the declaration. Source returns exact loaded JSON and canonical RC2 FlowDSL bound to graph identity/checksum. The initial context is an application start parameter, not a separate invented graph rule.

Run: workspaceId, opaque runId, revision, graphCode, graphRevision, definitionChecksum, effective SDK lang, state (nodeId, isTerminal, history including overflow_policy, context), payload (metadata, type, actual SDK edges and outputs). Context is the CONFIRMED snapshot. At root payload availability uses confirmed context; terminal outputs are empty. GET run returns null before entry. Idempotent start or EN/ES read never consolidates an unconfirmed candidate.

Preview: a POST because it accepts a bounded structured candidate; read-only in execution semantics. Uses ExecKernel::getPayload on the same hydrated local snapshot with debug:true and contextUpdates, not an imaginary SDK preview method. Identity and ownership checked against the persisted revision, including recheck after evaluation. Returns preview envelope: workspaceId, runId, revision, graphCode, graphRevision, definitionChecksum, lang, provenance=candidate-preview, nodeId, history, confirmedContext, candidateContext, actual edges and observations. Each observation exposes edgeId, availability, allowed, conditions (only evaluated traces, in order), blocked (null or actual type/rule/reason/ek_code and synthetic operand context). Failed condition trace includes reason, ek_code and context limited to key/operator/value/actual/has_key. Success traces carry only rule/result; do not invent operands as trace fields. Pair trace position with declaration order; later omitted rows after a failure are not evaluated. This fixed synthetic fixture permits only context_value diagnostics for score/bonus; unexpected diagnostics fail closed. No general debug switch, internal engine ID, arbitrary rule, or evaluator in BFF.

Candidate must be a JSON object with exactly score (integer 0..30) and bonus (Boolean); no coercion, extra keys, or arbitrary context. The same candidate and revision observed in preview must be used by the UI to enable a choice. Preview is not an authorization token: choose independently re-evaluates the submitted candidate using SDK navigate, with an atomic SQLite transaction and verified revision. The SDK's blocked transition is rejected with 422/transition_rejected/EK-SEC-NAV-002 only when state is unchanged. Preview never stores candidates or history, and a preview alone cannot authorize a different candidate. The UI must ignore delayed responses that do not match its current run/revision/candidate/locale. Never replay a mutation with uncertain outcome; inspect current state, including context.

Same-origin POST with exact Origin, bounded JSON body, allowed fields. Invalid candidate/input/language/edge 400, invalid/expired workspace 409, foreign/old run 404, stale revision 409, preview/choice on terminal 409, corrupted/changed definition or uncertain execution 503. Reset explicitly replaces owned run. All JSON responses no-store.
