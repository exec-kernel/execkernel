# Product Configurator — backend contract

[Español](API.es.md) · [Design](DESIGN.md)

Paths relative to /configurator/api. JSON no-store. Synthetic catalog, specifications and prices; no real purchase.

| Method | Route | Input | Response |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie if present | app, workspaceId, expiresAt; cookie if needed |
| GET | /catalog | — | catalog v1, profiles, budgets, components, base bundle |
| GET | /case | optional lang=en/es | {case: CaseView or null} |
| POST | /case | profileId, budgetMinor (integer), lang | 201 {case: CaseView} |
| POST | /case/preview | caseId, revision, lang; optional sku | PreviewView |
| POST | /case/next | caseId, revision, edgeId, lang; sku when applicable | {case: CaseView} |
| GET | /inspection | optional lang=en/es | mode, graphCode, provenance, graph; committed state/payload if a case exists |
| POST | /workspace/reset | empty or {} | new workspace and cookie |

Open workspace before starting. Exact Origin for POST, JSON object and allowlisted fields except empty reset body. HttpOnly/SameSite Strict cookie at /configurator/, Secure when configured. Opaque handle does not authorize access without valid owner cookie. One configuration per visitor, no implicit new authority during expired mutation.

CaseView: caseId (32 hex), revision (64 hex state precondition), graphCode, currency, profileId, budgetMinor, configuration {selected: object keyed by category, baseBundle, totalMinor, remainingMinor}, category (cpu/board/ram/gpu/psu or null), state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, localized real payload (type,nodeId,title,subtitle,description and edges with id/from/to/labels/availability/enabled/reported disabled reason or terminal outputs).

PreviewView: caseId, revision, nodeId, category, provenance=candidate-preview, options. Each option carries sku, actual engine edge, proposed factual candidate patch, projectedTotalMinor, projectedRemainingMinor, deltaMinor from committed total. With no SKU evaluate the entire current category (at most four); otherwise one candidate. Same snapshot/revision, independent engine evaluations, no writes. Only nodes 10/20/30/40/50/70. Keep GPU edge 704 belongs to committed payload, not a candidate. Do not treat no-candidate payload as definitive incompatibility. Next reconstructs candidate server-side and checks edge/SKU correspondence. Require SKU at selection except keep; reject SKU at acknowledgements and review. The graph owns eligibility and budget outcome; app computes facts and integer prices only. GPU replacement retains PSU and initial_gpu_id and replaces old cost. Choice and continuation are separate real transitions. Never accept facts, prices, context, snapshots or engine IDs from browser. Inspector projects committed state only.

Persistence: installed FilesystemSessionStore, SQLite ownership and metadata, bounded two-second app flock. Durable preassigned local ID/start intent; reconcile by reading actual store. Deletion intent retained until confirmed absence; missing active state fails closed. Persist graph revision and combined graph/catalog fingerprint; definition drift cannot silently reinterpret an existing case. Revision hashes committed state with handle salt. Preview/read/locale do not alter revision. No cross-store atomicity or distributed lock. Real workspace TTL 3600s, opportunistic cleanup at most eight expired cases and 32 empty visitors per pass plus shared visitor pruning; failed deletion retains ownership. No scheduler or extra services.

Errors: 400 invalid inputs/edge-SKU mismatch; 403 origin; 404 component/case; 409 workspace_required/case_exists/stale_revision/case_terminal/preview_not_available; 415 JSON required; 422 transition_rejected with real EK-SEC-NAV-002 and verified unchanged state; 503 workspace_busy/workspace_unavailable/case_reconciliation_required. Actual ekCode when observed. Read GET /case after uncertain outcomes, never blind retry.

Run SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout after preparing the verified artifacts as described in RELEASE.md. Graph, isolated store fault tests, HTTP, restart and isolation. The frontend consumes batch previews without mutating the saved configuration; confirmation and continuation remain separate SDK transitions. The optional technical inspector only displays committed state. Tab-local pending intents prevent blind mutation retries after reload.
