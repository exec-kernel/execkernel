---
title: "Session state and serialization contracts"
description: "Domain state, history, persistence envelopes, integrity signatures and the independent API's session snapshot."
---

Domain `SessionState`, store envelopes and standalone API `SessionSnapshot` are distinct formats. Importing an SDK snapshot does not restore backend state. See [Storing sessions](https://docs.execkernel.org/guides/session-storage/) for integration.

## Identify the representation

| Representation | Contains | Reconstruction or use |
|---|---|---|
| `SessionState::toArray()` | Graph identity, current node, context, history and timestamps | `SessionState::fromArray()` reconstructs a domain object. There is no session lookup ID in this array. |
| `SessionStatePersistenceSerializer::serialize()` | Domain fields plus `engine_version` and `time_snapshot` | Normalizes a persistable representation and checks an exact domain round trip. |
| Core filesystem document | Serialized state plus `session_id` | The filesystem store checks the embedded identity against the requested lookup ID. |
| Core in-memory entry | Serialized state under an application-supplied lookup key | The key identifies the session; `save()` does not add a `session_id` field to its value. |
| `ExecKernelApi\Application\Session\SessionSnapshot` | `sessionId`, `state`, `lang` and optional `writeVersion` | Server-side API object passed to the API's store port. |
| API SQL record | State JSON, duplicated query fields, language, write token and optional signature | The API validates the record and reconstructs its snapshot. |
| SDK snapshot | Client session representation | See the [PHP SDK](https://docs.execkernel.org/reference/php-sdk/) and [JavaScript SDK](https://docs.execkernel.org/reference/javascript-sdk/) references for their own fields. |

A [state export or debug trace](https://docs.execkernel.org/reference/state-export-replay/) has a different format. Neither is the core store envelope described here.

## Domain fields

Fields emitted by `SessionState::toArray()`; presence describes `fromArray()`. The persistence serializer has stricter requirements.

| Field | PHP value | Presence and meaning |
|---|---|---|
| `graph_code` | `string` | Required, nonblank. Canonical graph identity. |
| `flow_id` | `?int` | Optional; defaults to `null`. Legacy numeric graph identity. Numeric strings are rejected. |
| `current_node` | `int` | Required. ID of the current node. Node existence is checked when the state is used with a graph. |
| `context` | `array` | Defaults to `[]` when absent or `null`. Reconstructed through `Context::fromArray()` with the supplied policy. |
| `history` | `array` | Defaults to `[]` when absent or `null`. Reconstructed through `History::fromArray()`. |
| `created_at` | `int` | Required Unix timestamp in seconds. Session creation time. |
| `updated_at` | `int` | Required Unix timestamp in seconds. Latest recorded state update. |
| `last_transition_at` | `int` | Required Unix timestamp in seconds. Latest transition time. |
| `graph_version` | `?string` | Optional; defaults to `null`. Graph revision attached to the state. |
| `dsl_version` | `?string` | Optional; defaults to `null`. DSL/model version attached to the state. |

Invariant: `created_at <= last_transition_at <= updated_at`. Domain reconstruction requires integer IDs/timestamps, without positivity or string coercion.

`assertGraphCode(string $graphCode): void` requires exact graph-code equality. `assertGraphRevision(Graph $graph): void` additionally requires exact `graph_version` and `dsl_version` equality, including `null`. A snapshot of an old revision is not silently rebound to the latest graph.

### Context

Top-level keys must be strings accepted by `ContextValidationPolicy`. The default policy allows UTF-8 strings, integers, finite floats and booleans as values. It rejects `null`, objects, resources and arrays. Arrays require `allowArrays: true` and remain subject to the depth and value checks.

Reserved keys: `_execkernel`, `_history`, `_integrity`, `_session_age`. Whitelist and regex policies can restrict them further. See [Configuration and limits](https://docs.execkernel.org/reference/configuration-defaults-limits/).

### History

| Field | Contract |
|---|---|
| `edges` | Traversed integer edge IDs in retained order; defaults to `[]` in `History::fromArray()`. |
| `nodes` | Visited integer node IDs in retained order; defaults to `[]` in `History::fromArray()`. |
| `overflow_policy` | `preserve` or `reject`. Missing or `null` becomes `reject` during reconstruction. See the legacy forms below. |

`new History()` defaults to `preserve`, whereas `History::fromArray()` without a policy defaults to `reject`. `reject` throws when either history collection exceeds the configured budget. `preserve` retains the complete collection.

The persistence serializer requires both history collections to be lists. History alone does not provide the context updates and condition outcomes needed for historical replay.

### Domain example

State after edge 101 moves node 10 → 20:

```json
{
  "graph_code": "state-contract",
  "flow_id": 7,
  "current_node": 20,
  "context": {"reviewed": true},
  "history": {
    "edges": [101],
    "nodes": [10, 20],
    "overflow_policy": "preserve"
  },
  "created_at": 1767225600,
  "updated_at": 1767225601,
  "last_transition_at": 1767225601,
  "graph_version": "1.0.0",
  "dsl_version": "1.0"
}
```

[Download session-state-domain.json](https://docs.execkernel.org/examples/reference/session-state-domain.json).

## Persistence serializer

`ExecKernel\SessionStore\SessionStatePersistenceSerializer` exposes these operations:

| Signature | Result and checks |
|---|---|
| `serialize(SessionState $state, ?string $graphCode = null, ?string $engineVersion = null, ?array $timeSnapshot = null): array` | Optionally checks graph identity, adds `engine_version` and `time_snapshot`, normalizes, reconstructs the domain object and verifies exact equality with its original array. |
| `deserialize(array $payload, ?ContextValidationPolicy $contextPolicy = null, ?SessionIntegrityInterface $integrity = null, ?string $signature = null): SessionState` | Normalizes the payload and reconstructs state. An explicit context policy overrides the serializer's configured policy. |
| `normalize(array $payload): array` | Requires `context` and `history` arrays, and explicit `history.edges` and `history.nodes` lists. Copies declarative data and normalizes the three timestamps. |
| `encode(array $payload): string` | Encodes JSON with `JSON_PRESERVE_ZERO_FRACTION` and checks exact encode/decode equality. |
| `decode(string $json): array` | Requires a JSON object; rejects malformed JSON, duplicate keys and integer overflow. It does not by itself reconstruct or normalize a session. |
| `assertSessionId(array $payload, string $sessionId): void` | If `session_id` is present, requires strict equality with the lookup ID. |

Unlike direct domain reconstruction, `normalize()` accepts timestamp strings that `DateTimeEvaluator` can parse as absolute dates and converts them to integer seconds. Use explicit timezone offsets when exchanging date strings. `engine_version` and `time_snapshot` are persistence metadata; they are not domain fields and `deserialize()` does not restore them into `SessionState` or use them as a compatibility check.

The [filesystem envelope](https://docs.execkernel.org/examples/reference/session-state-store-envelope.json) adds these fields to the domain state:

```json
{
  "engine_version": null,
  "time_snapshot": null,
  "session_id": "state-session"
}
```

The full envelope is one object. Filesystem filenames derive from SHA-256 of the session lookup ID; identity is verified on load. `SessionState` has no `sessionId` property.

## Core store and conditional writes

| Core port | Signature |
|---|---|
| `SessionStoreInterface` | `save(string $sessionId, SessionState $state): SessionPersistenceResult` |
| | `load(string $sessionId): ?SessionState` |
| | `delete(string $sessionId): void` |
| `ConditionalSessionStoreInterface` | `supportsConditionalWrites(): bool` |
| | `getStateHash(SessionState $state): string` |
| | `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` |
| | `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` |

`SessionPersistenceResult`: `state: SessionState`, `persisted: bool`, `stateHash: ?string`, `warnings: array`. Basic filesystem and memory stores return persisted results without a state hash.

State hash: opaque versioning/store token, not a domain field, graph version or signature. Calculating a hash does not give a basic store conditional writes. See [Concurrent requests](https://docs.execkernel.org/guides/concurrency/).

## Integrity contracts

| Interface | Methods | Meaning |
|---|---|---|
| `SessionIntegrityInterface` | `sign(SessionState $state): string`; `verify(SessionState $state, string $signature): bool` | Authenticates a state snapshot. |
| `SessionBoundIntegrityInterface` | Adds `signForSession(string $sessionId, SessionState $state): string` and `verifyForSession(string $sessionId, SessionState $state, string $signature): bool` | Authenticates both the state and the session lookup identity. |

`HmacSessionIntegritySigner` uses HMAC SHA-256 with separate domains for snapshot and session-bound signatures. A session-bound signature cannot be moved to another session ID, and a snapshot signature does not substitute for it.

When an integrity verifier is supplied to `SessionState::fromArray()` or `deserialize()`, the signature can come from the explicit argument or from `integrity`/`signature` in the payload. Every supplied value must be the same nonempty string. Missing, conflicting or invalid signatures raise `SessionIntegrityException`. Without a verifier, reconstruction does not authenticate these fields.

`SignedSessionStore` requires session-bound integrity and a separate signature store. It checks signatures during load and confirms that a signature was stored after a state write. A signature-storage failure can therefore report that the state write already succeeded. It rejects wrapping an inner store that already advertises conditional writes; conditional persistence belongs outside this decorator. See [serialization and integrity](https://docs.execkernel.org/guides/session-storage/) for that composition.

## Accepted legacy forms

Legacy `truncate` data at or above the historical limit is rejected because previous loss cannot be ruled out. A shorter legacy history can be read with its marker; subsequent changes use preservation rather than truncating new history.

## Independent API snapshot and SQL record

**For implementers of a custom standalone API store.** If your application calls the API over HTTP, use the [Standalone HTTP API](https://docs.execkernel.org/reference/http-api-endpoints/) response contract instead.

The API's PHP object has this constructor:

```php
use ExecKernelApi\Application\Session\SessionSnapshot;

new SessionSnapshot(
    sessionId: $sessionId,
    state: $state,
    lang: $lang,
    writeVersion: null,
);
```

`sameContent()` compares session ID, language and encoded domain state, excluding `writeVersion`. `withWriteVersion(string $version): self` returns the snapshot with a token.

| API store operation | Contract |
|---|---|
| `save(SessionSnapshot $snapshot): void` | Ordinary write; different return type and argument list from the core port. |
| `load(string $sessionId): ?SessionSnapshot` | Returns an API snapshot, including language and persisted write token. |
| `delete(string $sessionId): void` | Removes the API session. |
| `createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot` | Conditional creation; returns the stored snapshot. |
| `saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot` | Requires the expected identity, token and content to match the stored snapshot; returns the new stored snapshot. |

The API's PDO implementation requires SQLite. Its row fields are `session_id`, `flow_id`, `current_node_id`, `payload_json`, `lang`, `created_at`, `updated_at`, `last_transition_at`, `write_version` and `signature`. `payload_json` contains the persistence envelope, including `session_id`. The duplicated numeric and time columns must agree with the decoded state.

The generated `write_version` is 32 lowercase hexadecimal characters and changes on each confirmed write. It belongs to this API persistence protocol. If a row has a signature, a configured verifier is required; when integrity is enabled, a missing or invalid session-bound signature is rejected. Unreadable records are errors, not absent sessions.

Public API wire format: [HTTP endpoints and payloads](https://docs.execkernel.org/reference/http-api-endpoints/), not the SQL record or `SessionSnapshot`.
