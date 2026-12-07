---
title: "JavaScript SDK reference"
description: "Look up JavaScript exports, TypeScript signatures, Session data, builders, events, fetch transport behavior and client-side snapshots."
---

`@execkernel/sdk` (CommonJS): runtime entry `index.js`, types `index.d.ts`. `ExecKernelClient` calls the service; `Session` holds normalized local state and payload. See [JavaScript and TypeScript quick start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) and [HTTP API](https://docs.execkernel.org/reference/http-api-endpoints/).

## Package exports

| Runtime export | Responsibility |
| --- | --- |
| `ExecKernelClient` | Start, restore, inspect, query status and delete sessions; inherits `EventEmitter`. |
| `Session` | Local session data, start/select operations and snapshot import/export. |
| `HttpTransport` | JSON requests through native or injected fetch. |
| `EventEmitter` | Best-effort application observers. |
| `ExecKernelError` | Normalized SDK and remote errors. |
| `ContextBuilder`, `EdgeChoiceBuilder` | Immutable input builders. |
| `PayloadTypeGuards` | Object with `isNodePayload` and `isTerminalPayload`. |
| `isNodePayload`, `isTerminalPayload` | The same predicates exported directly. |

Root type exports are `NodePayload`, `TerminalPayload`, `Payload`, `SessionState`, `SessionHistory`, `SessionTimestamps`, `Context`, `ContextValue`, `BuilderContext`, `BuilderContextValue`, `GraphInspectResponse`, `SessionStatusResponse`, `JsonObject`, `JsonValue` and `DeepReadonly<T>`. The entry also declares the options, transport, snapshot and request/response interfaces described below.

`JsonValue` is a JSON scalar, array or object; `JsonObject` is `Record<string, JsonValue>`. `DeepReadonly<T>` recursively exposes readonly properties and arrays in TypeScript. Runtime checks additionally reject non-finite numbers, unsafe integer numbers, circular data, sparse arrays, accessors and unsupported object types. A TypeScript annotation does not bypass those checks.

## Client options

`new ExecKernelClient(options: ExecKernelClientOptions)` takes:

| Option | Type | Default and behavior |
| --- | --- | --- |
| `baseUrl` | Required `string` | HTTP(S) service root; trailing slashes are removed. User information, query, fragment, spaces and control characters are rejected. |
| `flowId` | Required `string` | Default graph identifier for start and inspect; must be non-empty when used. |
| `apiKey` | Optional `string` | If present, sent as `Authorization: Bearer …`. |
| `fetchImpl` | Optional `typeof fetch` | Global fetch when available. A fetch implementation is required. |
| `lang` | Optional `string` | Included in start/resume requests and retained in local Session data. |
| `correlationId` | Optional `string \| null` | Defaults to `null`; included as `X-Correlation-Id` when present. |

Invalid URL/fetch configuration can throw `TypeError` during construction. These are configuration errors, before an asynchronous SDK operation.

No Node `engines` range is declared. Type declarations reference fetch types.

## Client methods

Client methods:

| Method | Result and operation |
| --- | --- |
| `startSession(context?: Context): Promise<Session>` | Defaults context to `{}`. Starts a server session and returns a Session with its validated response. |
| `inspect(flowId?: string): Promise<GraphInspectResponse>` | Uses the supplied identifier or the client's `flowId`. Posts `{flow}` to `/execkernel/graph/inspect`. |
| `status(sessionId: string): Promise<SessionStatusResponse>` | Gets `/execkernel/sessions/{encoded-id}/status` and validates any echoed identity. |
| `destroy(sessionId: string): Promise<boolean>` | Deletes `/execkernel/session/{encoded-id}`; resolves to whether `deleted === true`. |
| `restoreSession(session: string \| SessionSnapshotPayload): Promise<Session>` | Uses remote resume for an ID-only reference; imports locally when the object contains `state` or `payload`. |

For a string or an object containing only identity metadata, restoration posts `session_id` and the **client's** configured language to `/execkernel/session/resume`. A snapshot containing `state` or `payload` takes the local import branch and makes no request. In either case the returned Session has the client's transport and emitter.

Remote start/select/resume replies must include an outer session ID, a state object and a non-null payload. The SDK rejects conflicting identities, inconsistent node/terminal data and `persisted: false`. A failed operation does not replace the Session's previously confirmed local data.

## Session construction and accessors

`new Session(args?)` accepts `sessionId?: string`, `state?: SessionState` (default `{}`), `payload?: Payload | null` (default `null`), `transport?: SessionTransport | null`, `emitter?: EventEmitter | null`, `flowId?: string`, `lang?: string | null` and `correlationId?: string | null` (default `null`).

Local Session data does not require transport. Remote calls require transport and the relevant flow/session ID.

| Property or getter | Declared type and meaning |
| --- | --- |
| `sessionId` | Readonly optional string identifying the remote session. |
| `state` | Readonly `DeepReadonly<SessionState>`. |
| `currentPayload` | Readonly `DeepReadonly<Payload> \| null`. |
| `flowId`, `lang`, `correlationId` | Readonly configuration metadata; correlation defaults to null. |
| `currentNode` | `DeepReadonly<NodePayload> \| null`; null for a terminal payload or missing payload. |
| `context` | `DeepReadonly<Context> \| null`; null when the state has no context. |
| `history` | `DeepReadonly<SessionHistory \| number[]> \| null`. Falls back to top-level `edges/nodes` when present. |
| `timestamps` | `SessionTimestamps \| null`; a fresh projection of any supplied timestamps. |
| `transport`, `emitter` | Optional mutable references to the transport and observer object. |

State and payload are copied, validated and deeply frozen; snapshots and timestamps are detached. Reduced snapshots do not fabricate missing context or times.

### Session methods

| Signature | Behavior |
| --- | --- |
| `start(context?: Context): Promise<DeepReadonly<Payload>>` | Defaults context to `{}`. Posts `flow`, `context` and optional `lang` to start; replaces local data after a valid reply. Starting again creates another server session; it does not delete the old one. |
| `selectEdge(edgeId: number, context?: Context): Promise<DeepReadonly<Payload>>` | Posts `session_id`, `edge_id`, `context` (default `{}`) and local `lang` when supplied. Updates the Session after validation and returns its current payload. |
| `import(snapshot: SessionSnapshotPayload): this` | Validates and merges supplied local fields synchronously. Performs no HTTP request. |
| `export(): SessionSnapshotPayload & {state: SessionState; payload: Payload \| null; correlationId: string \| null}` | Returns a detached, mutable copy. |

An edge ID must be a JavaScript safe integer. The independent API ignores `lang` on `next` even though Session includes it; that endpoint uses the server snapshot's language.

A Session rejects overlapping start/select/import operations. Sessions created by one client also share an in-flight guard for the same session ID, covering remote restoration and deletion. This guard rejects overlap with `EK-SESSION-002`; it does not queue operations, lock another client or implement server-side concurrency control.

## Data types and normalization

| Type | Fields |
| --- | --- |
| `Context` | `Record<string, JsonValue>`. This is the SDK data type; the independent API has a narrower scalar-only request contract. |
| `BuilderContext` | `Record<string, BuilderContextValue>`; values are JSON scalars or flat arrays of JSON scalars. |
| `NodePayload` | Required `type: 'node'`, `nodeId: number`, `edges`; optional nullable `title`, `subtitle`, `description` and `extras`. |
| `TerminalPayload` | Required `type: 'terminal'`, `nodeId: number`, `outputs`; the same optional presentation fields. |
| `SessionHistory` | Optional `edges: number[]`, `nodes: number[]`, `overflow_policy: string`. |
| `SessionTimestamps` | Optional number fields `created_at`, `updated_at`, `last_transition_at`. |
| `GraphInspectResponse` | Required `nodes`, `edges` and `labels` arrays. Nodes contain `id/isTerminal`; edges contain `id/fromNode/toNode`; labels contain `edgeId/lang/text` and optional description/extras. |
| `SessionStatusResponse` | `currentNode: number`, optional nullable `nodeStatus: string` and `logsTail: unknown[]`. The current status normalizer returns null for missing status/log fields. |

`SessionState` makes its fields optional for reduced snapshots: `session_id`, `graph_code`, `flow_id` (number/string/null), `current_node`, `is_terminal`, `context`, `history` (object or number list), top-level `edges/nodes`, the three timestamps, and nullable `graph_version/dsl_version`.

Node edges contain `id` and optional `label`, `from`, `to`, `labels`, `enabled`, `availability` and `disabledReason`. Availability is `available | blocked | pending`. Edge labels contain `text` and optional nullable description/extras. Terminal outputs contain a required string `type` and optional nullable `url`, `label`, `lang`, `content` and `openBehavior`.

Normalization: payload `nodeId`, edge `id`, camelCase `disabledReason/openBehavior`, simple label from the first label if needed. Declared fields and extras are retained, not arbitrary output properties. State retains wire names; conflicting aliases fail. See [Node and terminal payloads](https://docs.execkernel.org/reference/node-terminal-payloads/).

Both predicates accept `unknown` and guard `DeepReadonly<NodePayload>` / `DeepReadonly<TerminalPayload>`. They check normalized shape (`type`, `nodeId`), not raw snake-case payloads, and do not freeze arbitrary input.

### Request and response declarations

The root types also include:

| Interface | Declared fields |
| --- | --- |
| `SessionStartPayload` | `flow: string`, optional `context: Context`, `lang: string`. |
| `SessionNavigatePayload` | `session_id: string`, `edge_id: number`, optional `context: Context` and `lang: string \| null`. |
| `SessionResumePayload` | `session_id: string`, optional `lang: string \| null`. |
| `EdgeChoicePayload` | `edge_id: number`, optional `context: BuilderContext` and `lang: string`. |
| `SessionResponsePayload` | Required `state: SessionState`, `payload: JsonObject`; optional `session_id`, `persisted: boolean` and `trace_id: string`. |
| `RequestScope` | Optional nullable `sessionId` and `correlationId`. |
| `SessionTransport` | `post(path: string, body: JsonObject, scope?: RequestScope): Promise<unknown>`. |

Type declarations do not waive remote identity/shape checks or server-side field restrictions.

## Snapshot contract and example

`SessionSnapshotPayload` has optional `sessionId`, `state`, `payload`, `flowId`, nullable `lang` and nullable `correlationId`. `SessionSnapshot` is an alias of this type. Exports use camelCase outer identifiers and always include state, payload and correlation ID. Import validates aliases, node/payload relationships and timestamp ordering. Changing session identity requires both state and payload, avoiding a mixture of two sessions.

Local snapshot example (synthetic node 4 and edge 7; no backend):

```javascript
const { Session } = require('@execkernel/sdk');

const session = new Session({
  sessionId: 'reference-session',
  state: { current_node: 4, context: { reviewed: false } },
  payload: {
    type: 'node', nodeId: 4, title: 'Review the record',
    edges: [{ id: 7, label: 'Confirm' }],
  },
});
const snapshot = session.export();
snapshot.state.context.reviewed = true;
const restored = new Session().import(snapshot);
```

Original context remains false; imported context is true. Neither operation creates, resumes or rewinds a backend session. Fetch server state with `client.restoreSession(sessionId)`.

[Runnable JavaScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cjs) and [TypeScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cts) examples. They include builders and payload guards. Original export:

```json
{
  "sessionId": "reference-session",
  "state": {"current_node": 4, "context": {"reviewed": false}},
  "payload": {
    "type": "node",
    "nodeId": 4,
    "title": "Review the record",
    "edges": [{"id": 7, "label": "Confirm"}]
  },
  "correlationId": null
}
```

## Builders

| Builder | Constructor and methods |
| --- | --- |
| `ContextBuilder` | `constructor(values?: BuilderContext)` with `{}` default; static `from(values?: BuilderContext): ContextBuilder`; `with(key: string, value: BuilderContextValue)`, `remove(key: string)` and `merge(values: BuilderContext)` return a new builder; `toObject()` and `toJSON()` return `BuilderContext`. |
| `EdgeChoiceBuilder` | `constructor(args?: {edgeId?: number \| null; context?: BuilderContext \| ContextBuilder; lang?: string \| null})`. Defaults are null, empty context and null. `withEdgeId(number)`, `withContext(BuilderContext \| ContextBuilder)` and `withLang(string \| null)` return a new builder. `toObject()/toJSON()` return `EdgeChoicePayload`; `toJson(): string` returns JSON text. |

Builders are frozen. ContextBuilder accepts null and flat scalar arrays, not nested lists/objects. Direct `Context` accepts broader JSON; the standalone API accepts only non-null scalar values.

An edge ID is required when exporting a choice. Empty context and null language are omitted. Pass the exported edge ID and context to `selectEdge`; that method does not accept a builder object.

## HttpTransport

Its constructor takes `{baseUrl, apiKey?, fetchImpl?, emitter?, correlationId?, sessionId?}`. Correlation and session IDs default to null. Methods are `post<T = JsonObject>(path: string, body?: JsonObject, scope?: RequestScope): Promise<T>`, `get<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>` and `delete<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>`. The post body defaults to `{}`. `setSessionId(id: string | null): void` and `setCorrelationId(id: string | null): void` change defaults for direct transport calls.

An explicit scope field overrides the transport default, including null to omit that header. Client-created Session operations supply their own scope. Requests set JSON content type, optional bearer/correlation/session headers and `redirect: 'manual'`. The SDK has no retry policy, timeout option or AbortSignal parameter; any added deadline must come from the fetch implementation you supply. It sends no SDK/API version declaration automatically.

The transport reads and validates a JSON object and rejects duplicate keys when raw response text is available. The generic result type `T` is not an additional runtime schema check.

## Errors and events

`ExecKernelError` extends `Error` with `ekCode: string`, `type: string`, `context: JsonObject`, optional `severity: string` and optional `hint: string | null`. Its constructor accepts a payload whose fields are optional: `ek_code`, `type`, `message`, `context`, `severity` and `hint`. TypeScript requires that payload argument; runtime JavaScript also accepts no argument. `isCode(prefix: string): boolean` checks a prefix, and static `fromUnknown(error: unknown): ExecKernelError` normalizes an existing error or envelope.

| Failure | Result |
| --- | --- |
| Invalid local data or inconsistent snapshot/response | Usually `EK-SESSION-002` with type `InvalidState` and `context.field`. Invalid session IDs/flow inputs can use `EK-INPUT-400`. |
| Fetch rejects | `EK-EXTERNAL-000`, type `NetworkError`. |
| Invalid JSON response | `EK-SYS-003` for 2xx; `EK-EXTERNAL-000` otherwise, type `InvalidResponse`. |
| HTTP 3xx–5xx or non-false/non-null `error` | Normalized remote error; status and valid trace header are attached to context. |
| Explicit `persisted: false` | `EK-SYS-002`, type `PersistenceError`. |

Remote code aliases `ek_code/ekCode/code` must agree; absent or conflicting codes fall back to `EK-EXTERNAL-000`. The independent API's missing-session response is HTTP 404 / `EK-SESSION-001`, rather than a synthesized domain session code. See [Error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/).

`EventEmitter.on(event: string, handler): () => void` returns an unsubscribe function; `off(event, handler): void` removes a handler; `emit(event, payload?): void` invokes observers. Handlers may return promises, but operation completion does not await them; thrown/rejected listener errors are contained.

| SDK event | Payload |
| --- | --- |
| `session:start` | The Session after successful start. |
| `session:node` / `session:terminal` | The normalized payload after start, selection or restoration. |
| `session:error` | A reduced `ExecKernelError` with structural code and safe HTTP/trace metadata. |
| `http:request` / `http:response` | Structural method, endpoint pattern and, for responses, status and error code when available. |

HTTP/error projections omit raw credentials and business bodies; session-success events expose application data. PHP event arrays have a separate contract.

## Accepted aliases and legacy forms

State accepts `session_id/sessionId`, `current_node/currentNode/node_id/nodeId` and `is_terminal/isTerminal`. Response declarations also accept `sessionId` as a session ID. Snapshot import accepts `session_id`, `flow_id` and `correlation_id` alongside the canonical camelCase identifiers. Conflicting aliases are rejected.

A supplied fetch response with only `json()` can be used as a legacy fallback; duplicate original JSON keys cannot be detected through that interface.
