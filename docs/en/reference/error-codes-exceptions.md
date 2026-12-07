---
title: "Error codes and exceptions"
description: "Core error codes, exception context, SDK representations and the standalone API's explicit HTTP mappings."
---

Match on the stable EK code, not diagnostic message text. Core uses `ekCode`/`ek_code`; the standalone API uses `error.code`; SDK representations are specified below.

## Central catalogue

All 87 catalogue codes, with a starting point for diagnosis. Some codes have multiple producers: inspect the associated context and do not infer a safe retry from the code alone.

Download the [machine-readable catalogue and exception index](https://docs.execkernel.org/examples/reference/error-codes-exceptions.json) for exact default messages and class names. A catalogue entry does not imply a dedicated class in every adapter.

### Graph validation and import

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-VALID-001` | General validation failure. **Check:** Inspect the validation message and context; validate the full definition before loading. | `FATAL` | `EmptyGraphException`, `FlowConfigurationException`, `GraphValidationException`, `InvalidMetadataException`, `InvalidNodeTypeException` |
| `EK-VALID-002` | Inconsistent graph structure. **Check:** Check node/edge references, terminal reachability and graph structure. | `FATAL` | `InconsistentGraphException` |
| `EK-VALID-003` | Strict validation requirements not met. **Check:** Correct strict-mode diagnostics rather than disabling validation. | `FATAL` | `StrictValidationException` |
| `EK-GRAPH-001` | Missing root node. **Check:** Declare one existing nonterminal root. | `FATAL` | `MissingRootError`, `MissingRootException` |
| `EK-GRAPH-002` | Multiple root nodes. **Check:** Keep exactly one root declaration. | `FATAL` | `MultipleRootsException` |
| `EK-GRAPH-003` | Duplicate node identifier. **Check:** Check node IDs for uniqueness and valid integer values. | `FATAL` | `DuplicateNodeIdException` |
| `EK-GRAPH-004` | Duplicate edge identifier. **Check:** Check edge IDs for uniqueness and valid integer values. | `FATAL` | `DuplicateEdgeIdException` |
| `EK-GRAPH-005` | Duplicate connection between nodes. **Check:** Remove duplicate connections with the same origin and destination. | `FATAL` | `DuplicateEdgeException` |
| `EK-GRAPH-006` | Edge references a missing node. **Check:** Ensure both endpoint IDs exist in the definition. | `FATAL` | `BrokenReferenceException` |
| `EK-GRAPH-007` | Terminal node has outgoing edges. **Check:** Remove outgoing edges from the terminal node or change its type. | `FATAL` | `TerminalNodeHasEdgesException` |
| `EK-GRAPH-008` | Node is unreachable from the root. **Check:** Connect the reported node to a path from the root, or remove it. | `FATAL` | `UnreachableNodeException` |
| `EK-GRAPH-060` | Graph or DSL version incompatible with the engine. **Check:** Compare graph, DSL and session revision assertions with the configured version policy. | `FATAL` | `VersionCompatibilityException` |
| `EK-IMPORT-001` | Schema node lacks a valid ID. **Check:** Supply a valid integer ID for each node. | `FATAL` | `ImporterMissingNodeIdException` |
| `EK-IMPORT-002` | Schema edge references a missing node. **Check:** Correct edge endpoints that reference absent nodes. | `FATAL` | `ImporterBrokenEdgeReferenceException`, `UnknownNodeError` |
| `EK-IMPORT-003` | Unsupported schema rule type. **Check:** Check the input rule name and its supported import form or registered extension. | `FATAL` | `ImporterUnsupportedRuleException` |
| `EK-IMPORT-004` | Invalid schema terminal output. **Check:** Check terminal IDs, output types and required fields. | `FATAL` | `ImporterInvalidTerminalOutputException`, `InvalidTerminalError` |
| `EK-IMPORT-005` | Malformed JSON schema input. **Check:** Read the reason and field; correct malformed records, mixed representations or conflicting aliases. | `FATAL` | `ImporterMalformedSchemaException` |

### Loading, presentation and outputs

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-META-001` | Duplicate metadata for a node and language. **Check:** Keep one metadata record per node and language. | `WARNING` | `DuplicateMetadataException` |
| `EK-META-002` | Duplicate label for an edge and language. **Check:** Keep one label per edge and language. | `WARNING` | `DuplicateLabelException` |
| `EK-META-003` | Unrecognized language. **Check:** Check the requested language against the graph and security policy. | `WARNING` | `UnknownLanguageException` |
| `EK-META-004` | Required metadata or label unavailable. **Check:** Supply the required title or label for the default language. | `WARNING` | `MissingLabelException`, `MissingMetadataException`, `NodeMetadataMissingException` |
| `EK-WARN-033` | Deprecated import/export element. **Check:** Read the warning and replace the deprecated element or correct the compatibility declaration. | `WARNING` | Catalogue entry |
| `EK-OUTPUT-001` | Outputs attached to a nonterminal node. **Check:** Attach outputs only to terminal nodes. | `FATAL` | `NonTerminalOutputException` |
| `EK-OUTPUT-002` | Invalid or missing output. **Check:** Check the output type, required content/URL and validator result. | `FATAL` | `InvalidOutputException`, `InvalidOutputFormatException`, `MissingOutputException` |
| `EK-LOADER-001` | Invalid ArrayGraphLoader input. **Check:** Check that the loader receives the required array representation. | `FATAL` | `LoaderInvalidArrayException` |
| `EK-LOADER-002` | SQL loader query failure. **Check:** Check the PDO connection, query error and repository configuration. | `FATAL` | `SqlLoaderQueryException` |
| `EK-LOADER-003` | Broken or incompatible SQL schema. **Check:** Compare the actual SQL schema with the required graph tables. | `FATAL` | `BrokenSqlSchemaException` |
| `EK-LOADER-004` | Importer or DSL parsing failure. **Check:** Inspect format, reason and line/column when available; correct the JSON or DSL input. | `FATAL` | `ImporterParseException`, `MermaidSyntaxError` |

### Rules and time syntax

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-RULE-001` | Unknown rule type. **Check:** Use a registered evaluator rule name, not an import-only alias. | `RULE_FAILURE` | `UnknownRuleTypeException` |
| `EK-RULE-002` | Malformed rule. **Check:** Check the reported rule, field and reason against its parameter contract. | `RULE_FAILURE` | `InvalidRuleFormatException` |
| `EK-RULE-003` | Edge conditions are not satisfied. **Check:** Inspect condition results and current context/history; select an available alternative. | `BLOCKER` | `ConditionEvaluationException`, `EdgeConditionBlockedException` |
| `EK-RULE-004` | Condition references a missing edge; also used by a rule evaluation timeout. **Check:** Distinguish a missing edge reference from an elapsed-time overrun using exception context. | `RULE_FAILURE` | `BrokenConditionReferenceException`, `RuleEvaluationTimeoutException` |
| `EK-RULE-006` | Rule circuit breaker is open. **Check:** Inspect repeated handler failures and its circuit recovery policy; fix the failing handler. | `RULE_FAILURE` | `RuleCircuitOpenException` |
| `EK-RULE-021` | Sandbox execution failure. **Check:** Inspect the sandbox failure and driver configuration; correct the handler or execution environment. | `RULE_FAILURE` | `SandboxRuntimeException` |
| `EK-RULE-022` | Invalid sandbox return value. **Check:** Make the handler return the required boolean result. | `RULE_FAILURE` | `SandboxInvalidReturnException` |
| `EK-FATAL-003` | Sandbox unavailable. **Check:** Configure a supported sandbox driver before executing custom handlers. | `FATAL` | `SandboxDriverUnavailableException` |
| `EK-DSL-001` | Invalid TimeDSL syntax. **Check:** Read the parser reason and correct the temporal clause syntax. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-002` | Invalid TimeDSL block header. **Check:** Use a valid time-block header for the intended edge. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-003` | Unclosed TimeDSL block. **Check:** Close the time block with the required delimiter. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-004` | Cron mixed with temporal-window rules. **Check:** Use cron separately from incompatible temporal-window clauses. | `RULE_FAILURE` | Catalogue entry |
| `EK-DSL-005` | Additional rules attached to cron. **Check:** Remove incompatible additional rules from the cron declaration. | `RULE_FAILURE` | Catalogue entry |
| `EK-DSL-006` | Invalid TimeDSL date range. **Check:** Check calendar dates and the order of the bounds. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-007` | Invalid TimeDSL time range. **Check:** Check the clock-literal syntax and supported range form. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-008` | Invalid TimeDSL weekday. **Check:** Use supported weekday abbreviations. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-009` | Invalid TimeDSL session-age range. **Check:** Use nonnegative integer second bounds in the correct order. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-010` | Unknown TimeDSL expression. **Check:** Use a supported TimeDSL clause. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-011` | Invalid TimeDSL date. **Check:** Correct the date literal and calendar value. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-012` | Invalid TimeDSL time. **Check:** Correct the time literal and clock value. | `RULE_FAILURE` | `TimeDslException` |
| `EK-DSL-013` | Unknown TimeDSL edge. **Check:** Check that the referenced edge exists. | `RULE_FAILURE` | `TimeDslException` |

### Navigation, sessions and persistence

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-CYCLE-002` | Direct self-loop. **Check:** Remove the edge that connects a node to itself. | `BLOCKER` | `DirectCycleException` |
| `EK-CYCLE-003` | Risk of an infinite loop. **Check:** Review the graph pattern and ensure there is a usable route to a terminal. | `BLOCKER` | `InfiniteLoopRiskException` |
| `EK-SELECT-001` | Invalid edge selection for the current state. **Check:** Refresh the current session payload and select an existing outgoing edge. | `BLOCKER` | `EdgeNotAllowedException`, `EdgeNotFoundException`, `InvalidEdgeSelectionException` |
| `EK-SELECT-002` | Invalid destination node. **Check:** Verify the destination node against the graph revision used by the session. | `BLOCKER` | `InvalidNodeSelectionException`, `NodeNotFoundException` |
| `EK-SELECT-003` | No edge selected. **Check:** Supply the selected edge ID. | `BLOCKER` | `MissingSelectionException` |
| `EK-CYCLE-001` | Edge already used in this session. **Check:** Inspect used-edge history and choose another available edge; do not erase history. | `BLOCKER` | `EdgeReuseException` |
| `EK-SESSION-001` | Session not found. **Check:** Check session ID, environment and store expiry/deletion; start a new session only when appropriate. | `BLOCKER` | `SessionNotFoundException` |
| `EK-SESSION-002` | Invalid or corrupt session state. **Check:** Inspect the state reason, identity, node, history and timestamps before reconstruction. | `FATAL` | `InvalidSessionStateException`, `SessionStateCorruptedException` |
| `EK-SESSION-003` | Context key unavailable. **Check:** Provide the required validated context value or handle its absence. | `BLOCKER` | `ContextAccessException`, `ContextKeyMissingException` |
| `EK-STATE-004` | Cannot continue from a terminal node. **Check:** Return the terminal result instead of choosing another edge. | `BLOCKER` | `TerminalNodeTransitionException` |
| `EK-STATE-007` | Session persistence conflict. **Check:** Reload the confirmed session after the write conflict before deciding whether to repeat the choice. | `BLOCKER` | `SessionPersistenceConflictException` |
| `EK-LOCK-001` | Session lock could not be acquired. **Check:** Inspect lock ownership and provider availability; recover the confirmed session before retrying. | `BLOCKER` | `SessionLockNotAcquiredException` |
| `EK-RACE-001` | Concurrent navigation detected. **Check:** Load the latest state and resolve competing requests before selecting again. | `BLOCKER` | `ConcurrentNavigationException` |

### Security and performance

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-PERF-001` | Engine operation or navigation duration exceeded. **Check:** Inspect measured duration and configured navigation/operation budget; investigate slow work. | `BLOCKER` | `NavigationTimeExceededException`, `NodeExecutionTimeExceededException` |
| `EK-PERF-002` | Custom rule duration exceeded. **Check:** Inspect the custom-rule duration and configured budget; optimize or configure it appropriately. | `BLOCKER` | `UserRuleTooSlowException` |
| `EK-PERF-003` | Payload size or context entry limit exceeded. **Check:** Inspect payload type, size/entries and limit; reduce unnecessary payload or context data. | `BLOCKER` | `ContextLimitExceededException`, `PayloadTooLargeException` |
| `EK-SEC-NAV-001` | Invalid edge for the current node. **Check:** Check the selected edge against the current node and graph. | `BLOCKER` | `InvalidEdgeException` |
| `EK-SEC-NAV-002` | Edge blocked by its conditions. **Check:** Inspect rule, reason and underlying error code; distinguish false conditions from execution failures. | `BLOCKER` | `ForbiddenEdgeException` |
| `EK-SEC-CYC-001` | Repeated edge in the session. **Check:** Check used-edge history and select an available alternative without resetting the history. | `BLOCKER` | `CycleBreakerViolationException` |
| `EK-SEC-CON-001` | Invalid or failed rule. **Check:** Inspect the failed rule and underlying evaluation error; fix the rule or its inputs. | `RULE_FAILURE` | `RuleFailureException` |
| `EK-SEC-CTX-001` | Invalid or prohibited context key. **Check:** Check invalid keys against reserved names, whitelist and regex policy. | `BLOCKER` | `InvalidContextKeyException` |
| `EK-SEC-LOD-001` | Invalid or corrupt graph structure. **Check:** Inspect the underlying validation code and correct the graph before loading. | `FATAL` | `InvalidGraphStructureException` |
| `EK-SEC-SES-001` | Session integrity failure. **Check:** Verify state/signature pairing, session ID and integrity key configuration before reuse. | `BLOCKER` | `SessionIntegrityException` |
| `EK-SEC-POL-001` | Edge prohibited by security policy. **Check:** Check whether the requested edge is permitted by the application policy. | `BLOCKER` | `ForbiddenEdgePolicyException` |
| `EK-SEC-POL-002` | Maximum traversal depth exceeded. **Check:** Inspect current traversal depth and the configured maximum; use an appropriate allowed route. | `BLOCKER` | `MaxDepthExceededException` |
| `EK-SEC-POL-003` | Transition frequency limit exceeded. **Check:** Respect the configured transition-frequency limit before another choice. | `BLOCKER` | `TransitionRateLimitExceededException` |
| `EK-SEC-POL-004` | Session-state size limit exceeded. **Check:** Inspect the configured state-size limit and reduce unnecessary state data. | `BLOCKER` | `SessionStateSizeExceededException` |

### API, replay, versioning and system

| Code | Meaning and what to check | Severity | Exception types |
| --- | --- | --- | --- |
| `EK-API-001` | Invalid request. **Check:** Check the request shape, field types and identity selectors for the actual HTTP surface. | `BLOCKER` | `InvalidFlowIdException`, `MalformedRequestException` |
| `EK-API-002` | Missing required parameter. **Check:** Supply the missing required field. | `BLOCKER` | `MissingParameterException` |
| `EK-API-003` | Unauthorized request. **Check:** Check the configured access policy and credentials; do not expose secrets. | `BLOCKER` | `UnauthorizedException` |
| `EK-API-004` | Flow not found. **Check:** Check the graph identity and configured catalogue. | `BLOCKER` | `FlowNotFoundException`, `MissingFlowException` |
| `EK-REPLAY-001` | Incomplete or inconsistent session data for replay. **Check:** Verify complete evidence, identity, window selectors and the no-effects requirement. | `BLOCKER` | `ReplayMissingSessionDataException` |
| `EK-REPLAY-002` | Incompatible replay engine version. **Check:** Compare recorded and requested engine compatibility versions. | `BLOCKER` | `ReplayIncompatibleEngineVersionException` |
| `EK-REPLAY-003` | Nondeterministic rule encountered during replay. **Check:** Use a deterministic supported rule for reevaluation or strict reconstruction of recorded evidence. | `RULE_FAILURE` | `ReplayNonDeterministicRuleException` |
| `EK-VERSION-100` | Incompatible SDK/API declaration. **Check:** Check both declared SDK/API versions against the supported policy matrix. | `BLOCKER` | `SdkApiCompatibilityException` |
| `EK-SYS-001` | Unexpected error. **Check:** Use the trace ID and diagnostic logs to investigate; do not assume an uncertain write failed. | `FATAL` | `UnexpectedException` |
| `EK-SYS-002` | External dependency failure. **Check:** Check the failing dependency and reconcile any unconfirmed persistence before retrying. | `FATAL` | `DependencyFailureException` |
| `EK-SYS-003` | Serialization failure. **Check:** Check the serialized data, encoding and expected response shape. | `FATAL` | `SerializationException` |

## Additional producer codes and overlapping meanings

Validation stages can supply a code to `GraphValidationException` instead of using its general default.

| Code | Producer meaning |
| --- | --- |
| `EK-GRAPH-003` / `004` | Structural validation also uses these for missing/invalid node or edge IDs. Read the message and context to distinguish them from duplicates. |
| `EK-GRAPH-010` | Invalid/missing endpoint reference or invalid condition edge reference. |
| `EK-GRAPH-011` | Orphan metadata/output or invalid label reference. |
| `EK-GRAPH-020` | Terminal root or nonterminal node without outgoing edges. |
| `EK-GRAPH-021` | Terminal node with outgoing edges. |
| `EK-GRAPH-030` | Invalid endpoint representation or node/edge structural relationship. |
| `EK-GRAPH-031` | Direct self-loop. |
| `EK-GRAPH-032` | Duplicate origin/destination connection. |
| `EK-GRAPH-040` | Invalid condition/parameters, or a statically proven contradictory conjunction. |
| `EK-GRAPH-041` | Invalid custom handler, handler outside the allowlist, or missing allowlist in strict custom-rule validation. |
| `EK-GRAPH-050` | Node unreachable from the root. |
| `EK-GRAPH-051` | No terminal or no structural path to a terminal. |
| `EK-VALIDATION-001` | `TemporalValidationException`: invalid temporal data or ordering. |

An array-loader boundary can wrap these as `EK-SEC-LOD-001` while retaining `validation_ek_code` in context. The [graph schema](https://docs.execkernel.org/reference/graph-schema/) explains validation entry points.

Other constructors and parsers add these codes outside the central catalogue:

| Code | Exception or source | Meaning and useful data |
| --- | --- | --- |
| `EK-PERF-004` | `HistoryLimitExceededException` | `history_type`, `entries`, `max_entries`; rejected history overflow. |
| `EK-PERSIST-003` | `SessionPersistenceTimeoutException` | `operation`, `duration_ms`, `max_ms`, `session_id`. |
| `EK-TIME-002` | `SessionExpiredException` | `session_start`, `session_age`, `session_ttl`, `reason`, `idle_age`, `idle_ttl`, `hard_expiration`. |
| `EK-INPUT-400` | Core middleware `RequestInputException` | Invalid request fields or conflicting declarations; context depends on the caller. |
| `EK-INT-999` | Core error conversion | Unhandled non-domain failure; generic public message and exception class. |
| `EK-DSL-014` | `TimeDslException` | `reason=duplicate_clause`. |
| `EK-DSL-015` | `TimeDslException` | Missing reference date or unresolved `today` marker. |
| `EK-DSL-016` | `TimeDslException` | Trailing input after a time block. |
| `EK-DSL-017` | `TimeDslException` | Empty time block. |
| `EK-DSL-018` | `TimeDslException` | Invalid cron expression. |
| `EK-DSL-019` | `TimeDslException` | Invalid integer. |

`EK-RULE-004` has two distinct constructors: `BrokenConditionReferenceException` carries `condition_id` and `edge_id`; `RuleEvaluationTimeoutException` carries `duration_ms`, `max_ms`, `rule` and optional `edge_id`. The code alone cannot distinguish them.

`EK-PERF-003` can describe payload bytes or context entries. `PayloadTooLargeException` supplies `size_bytes`, `max_bytes`, `payload_type` and `node_id`; `ContextLimitExceededException` supplies `entries`, `max_entries`, `estimated_bytes`, `payload_type` and `policy`.

## Context used for application decisions

| Failure | Fields to inspect | Relevant contract |
| --- | --- | --- |
| Invalid context key | `invalid_keys` | [Configuration and limits](https://docs.execkernel.org/reference/configuration-defaults-limits/). |
| Invalid state | `reason` and field-specific data | [State serialization](https://docs.execkernel.org/reference/session-state-serialization/). |
| Malformed rule | `rule`, `field`, `reason` where supplied | [Rule parameters](https://docs.execkernel.org/reference/rules-condition-parameters/). |
| Blocked navigation | `ForbiddenEdgeException`: `edge_id`; optional `rule`, `reason`, `blocked_ek_code` and `details` | The outer code is `EK-SEC-NAV-002`; the underlying condition code can differ. |
| Persistence conflict | `session_id`; optional `expected_hash` and `actual_hash` | [Concurrency and revisions](https://docs.execkernel.org/guides/concurrency/). |
| Lock unavailable | `session_id`; optional `lock_key` and `ttl_seconds` | Lock-provider state; a later retry is an application decision. |
| Integrity failure | `reason` and producer-supplied data | Verify the persisted representation and key configuration before reuse. |
| Replay failure | `reason`, `expected_version`/`actual_version` or `rule_type` | [State export and replay](https://docs.execkernel.org/reference/state-export-replay/). |

These are available diagnostic fields, not a closed schema guaranteed on every wire error. A remote adapter may intentionally omit domain context.

## Core exception fields and conversion

Core exceptions derive from `ExecKernel\Exception\ExecKernelException`.

| Member | Contract |
| --- | --- |
| `ekCode: string` | Readonly ExecKernel identifier such as `EK-STATE-007`. |
| `getMessage(): string` | Explanation supplied by the producer; do not parse it as a stable identifier. |
| `context: array` | Readonly associated data. Fields depend on the exception and call site. |
| `severity: string` | Readonly severity; explicit value, catalogue default or family fallback. |
| `hint: ?string` | Optional readonly recovery hint. |
| `httpStatus(): int` / `getCode()` | The exception's integer status, default `400` unless overridden. It is not `ekCode` and does not dictate every adapter's HTTP mapping. |

Severity: `INFO`, `WARNING`, `RULE_FAILURE`, `BLOCKER`, `FATAL`. Not a universal HTTP status, retry or process-exit policy.

`ExecKernel::toErrorResponse` converts a core exception to `{"error": …}` with `ek_code`, `message`, `severity`, `context`, `hint` and a Unix `timestamp`. It also emits error observations. For example, a `SessionNotFoundException('session-ref')` converted at timestamp `1700000000` yields:

```json
{
  "error": {
    "ek_code": "EK-SESSION-001",
    "message": "Session not found.",
    "severity": "BLOCKER",
    "context": {"session_id": "session-ref"},
    "hint": null,
    "timestamp": 1700000000
  }
}
```

Unrelated Throwable conversion: `EK-INT-999`, FATAL, exception class in context, generic message.

`ExceptionFactory::fromCode(string $code, array $context = []): ExecKernelException` and `fromArray(array $data): ExecKernelException` reconstruct errors. A concrete exception is used only when it can preserve the supplied code, message, metadata and context faithfully; otherwise the result is `GenericExecKernelException`. Code aliases `ek_code`, `ekCode` and `code` must agree when present in a wire envelope. Invalid or conflicting wire codes fall back to `EK-SYS-001` in this factory.

Ordinary PHP `InvalidArgumentException`, `TypeError`, `ValueError` are not automatically domain errors.

## Standalone API mappings

The standalone API has an explicit exception mapper. Its ordinary mapped response is:

```json
{
  "error": {
    "code": "EK-SESSION-001",
    "message": "Session not found.",
    "details": {
      "http": 404,
      "trace_id": "request-ref-01"
    }
  }
}
```

Example missing session (404); explicit engine expiry is 410. Trace ID correlates the request. Mapper uses fixed public messages and omits arbitrary Core context.

| Observed API code | HTTP status | Mapped condition |
| --- | --- | --- |
| `EK-INPUT-400`; `EK-API-001` for domain malformed request | 400 | Invalid JSON or request fields |
| `EK-SEC-CTX-001`, `EK-PERF-003`, `EK-META-003` | 400 | Invalid context key, context limit or unknown language |
| `EK-HTTP-404` | 404 | Unknown route |
| `EK-API-004`, `EK-SELECT-002` | 404 | Unknown graph or missing target node |
| `EK-SESSION-001` | 404 | Missing session (including expired entries no longer returned by the store) |
| `EK-TIME-002` | 410 | Explicit engine session expiration |
| `EK-SEC-NAV-001`, `EK-SELECT-001` | 400 | Invalid edge or selection |
| `EK-SEC-NAV-002`, `EK-RULE-003`, `EK-SEC-CON-001`, `EK-SEC-POL-001/002/004` | 403 | Blocked edge, rule rejection or security policy |
| `EK-SEC-CYC-001`, `EK-CYCLE-001/002/003` | 409 | Reused edge or cycle |
| `EK-STATE-004/007`, `EK-RACE-001`, `EK-LOCK-001`, `EK-SEC-SES-001`, `EK-PERF-004` | 409 | Terminal transition, persistence or concurrency conflict, integrity or history limit |
| `EK-SEC-POL-003` | 429 | Engine transition limit |
| `EK-API-003` | 401 | Deployment bearer rejection |
| `EK-RATE-429` | 429 | Request rate limit |
| `EK-HTTP-405` | 405 | Method not allowed |
| `EK-ENGINE-500` | 500 | Unhandled engine/adapter fault |
| `EK-ENGINE-500` | 503 | Deployment bootstrap/backend unavailable |
| `EK-INPUT-400` | 413 | Nginx request body limit |

Nginx uses `EK-RATE-429` for ingress request limits, with only `http` and `trace_id` in the error details. The engine returns `EK-SEC-POL-003` when its optional transition-frequency policy rejects a choice.

Known safe codes use fixed public messages; unknown/internal errors are generic. Core HTTP has its own envelope with shared known status mapping.

## SDK representations and transport failures

The PHP SDK uses the namespace `ExecKernel\Exceptions`, distinct from `ExecKernel\Exception` in Core. Both the local and HTTP clients map the original EK code. The `SESSION`, `STATE`, `CYCLE` and `SELECT` families, plus `EK-SEC-NAV-001`, `EK-SEC-CYC-001`, `EK-TIME-002`, `EK-SEC-SES-001`, `EK-RACE-001` and `EK-LOCK-001`, map to `ExecKernelInvalidStateException`. Other mapped errors use the neutral `ExecKernelExecutionException`. For example, an absent session is `EK-SESSION-001` in either client. HTTP responses additionally carry status and trace metadata.

Connection and timeout failures use `ExecKernelConnectionException` and `ExecKernelTimeoutException`. Transport eligibility is recorded by `details.retryable_transport`; operation mutability and configured `RetryPolicy` still control whether a request repeats. A generic unexpected local throwable is wrapped with `EK-SYS-001`. A generic transport failure can use `EK-SYS-002` with retry disabled.

JavaScript `ExecKernelError` exposes `ekCode`, `type`, `context`, optional `severity` and `hint`; `isCode(prefix)` performs a prefix check. `fromUnknown` accepts core/API envelope aliases and merges diagnostic details with context, preserving valid HTTP/trace metadata. Invalid or contradictory codes use `EK-EXTERNAL-000`.

| JavaScript transport failure | Result |
| --- | --- |
| Fetch rejects | `EK-EXTERNAL-000`, type `NetworkError`. |
| Invalid JSON on a successful HTTP response | `EK-SYS-003`. |
| Invalid JSON on HTTP `300` or greater | `EK-EXTERNAL-000`. |

Retry eligibility is transport- and operation-specific. See [PHP SDK](https://docs.execkernel.org/reference/php-sdk/), [JavaScript SDK](https://docs.execkernel.org/reference/javascript-sdk/), [Errors and recovery](https://docs.execkernel.org/guides/errors/).

Extensions may propagate ordinary exceptions or caller-defined codes; no universal catalogue code is imposed.
