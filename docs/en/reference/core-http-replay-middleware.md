---
title: "Embedded HTTP middleware"
description: "Embed the Core HTTP adapter: dependencies, routes, fields, responses and access boundaries."
---

`ExecKernelHttpMiddleware` is a framework-independent Core adapter that your application mounts around the engine. It does not expose the [standalone HTTP API](https://docs.execkernel.org/reference/http-api-endpoints/) or [replay middleware](https://docs.execkernel.org/reference/state-export-replay/#replay-middleware-and-required-ports).

## Which HTTP interface?

| Capability | Standalone HTTP API | Embedded HTTP middleware |
|---|---|---|
| Host | Separate Slim service | Core PHP adapter mounted by your application |
| Session store | API snapshot and store | Core SessionState and store |
| Start identity and time | Server-generated session ID and time | Optional client-supplied `session_id` and `timestamp` |
| Language on next | Start language stored by the API | Graph default or first allowed language |
| Graph inspect and session status | Available | Not available |
| Access control | Bearer token in the supplied deployment | Host must configure access |
| Errors | `error.code`, `message`, `details` | `error.ek_code`, severity, context and HTTP metadata |

## Request and response objects

Both objects are in `ExecKernel\Application\Api\Middleware`.

| Type | Constructor and methods |
| --- | --- |
| `HttpRequest` | `__construct(string $method, string $path, array $body = [], array $query = [], array $headers = [])`. Getters: `getMethod(): string`, `getPath(): string`, `getBody(): array`, `getQuery(): array`, `getHeaders(): array`. |
| `HttpResponse` | `__construct(int $status, array $body)`. Getters: `getStatus(): int`, `getBody(): array`, `getHeaders(): array`; serialization: `toJson(): string`. |

These adapters do not implement PSR-15. Your host adapts HTTP and validates raw JSON; `HttpRequest` takes decoded arrays and cannot detect duplicate wire keys. The response supplies status, headers and JSON body.

`HttpResponse` supplies `Content-Type: application/json` and, when its body contains `trace_id`, `X-Trace-Id`. Invalid trace values are replaced. `toJson()` preserves fractional numbers and throws on JSON encoding failure.

## Live middleware dependencies

`ExecKernelHttpMiddleware` takes these constructor parameters, in order:

| Parameter | Type and default |
| --- | --- |
| `engine` | Required core `ExecKernel`. |
| `loader` | Required `GraphLoaderInterface`. |
| `sessionStore` | Required core `SessionStoreInterface`. |
| `normalizer` | `HttpRequestNormalizer = new HttpRequestNormalizer()`. |
| `validator` | `FlowRequestValidator = new FlowRequestValidator()`. |
| `responses` | `?FlowHttpResponseFactory = null`; constructs the standard factory with the engine and `ErrorHttpMapper`. |
| `versionValidator` | `?SdkApiCompatibilityValidator = null`. |
| `logger` | `?ExecKernelLoggerInterface = null`; defaults to a null logger. |
| `metricsCollector` | `?MetricsAdapterInterface = null`; defaults to a null collector. |

The dispatch entry is `handle(HttpRequest $request): HttpResponse`. Public `start`, `next`, `resume` and `destroy` methods have the same request/response signature. Direct start/next/resume calls validate their operation payload but do not perform `handle`'s route/method dispatch; the host must route them correctly. Direct destroy still normalizes and checks the delete route.

### Live routes and fields

`handle` normalizes method case and trailing slashes, then dispatches:

| Method and path | Consumed fields |
| --- | --- |
| `POST /execkernel/session/start` | Required `flow`; optional `context`, `lang`, `session_id`, `timestamp`. |
| `POST /execkernel/session/next` | Required `session_id`, `edge_id`; optional `context`, `timestamp`. |
| `POST /execkernel/session/resume` | Required `session_id`; optional `lang`, `timestamp`. |
| `DELETE /execkernel/session/{session_id}` | Path session ID; a body ID, if supplied, must agree. |

| Field | Boundary rule |
| --- | --- |
| `flow` | String or integer; a string must be non-empty after trimming for the check. The validator does not impose the independent API's positive-integer rule. The loader must resolve it. |
| `session_id` | Non-empty string without leading/trailing whitespace. Start may omit it or use null, generating `bin2hex(random_bytes(10))`. |
| `edge_id` | PHP integer from the decoded request; numeric strings are rejected. |
| `context` | PHP array; default `[]`. The engine's context policy then validates keys, values and limits. Explicit null is invalid. |
| `lang` | Optional string or null. Start/resume use explicit language, graph default or the first allowed language. |
| `timestamp` | Optional integer or null. Null lets the engine supply its time; the engine still enforces its state/time rules. |

Next loads the saved session and uses the graph's default/first allowed language; it does not consume `lang` or persist a start-time presentation language. Resume regenerates presentation without writing a replacement state. This differs from the independent API, which stores the start language in its API snapshot.

Delete decodes its single path segment with `rawurldecode`, rejects malformed percent escapes and conflicting body identity, then calls the store's delete. Unknown methods/paths through this middleware produce an input error, HTTP 400 / `EK-INPUT-400`. There are no inspect or status routes here.

### Live responses and persistence

| Operation | Success body, HTTP 200 |
| --- | --- |
| Start / next | `session_id`, `state`, `payload`, `trace_id` and boolean `persisted`. |
| Resume | `session_id`, `state`, `payload` and `trace_id`. |
| Delete | `session_id`, `deleted: true` and `trace_id`. |

Conditional core stores are used when they advertise support: start uses create-if-absent and next saves with the hash of the state loaded by the middleware. Client-supplied state or expected-revision fields are not a replacement for that stored state.

A store can explicitly report `persisted: false`. The middleware returns that flag with the computed result and discards deferred success events. When persistence is confirmed, it verifies the returned state's content and publishes those events. Thrown or inconsistent save results become dependency errors. Both SDKs reject a remote session reply that explicitly says persistence was not confirmed.

The live middleware obtains its trace ID from a valid version-00 `traceparent` first, then `X-Trace-Id`, otherwise generates one. Logger and metrics failures are contained. The middleware itself does not add authentication or a rate limiter.

### SDK/API version declarations

The optional version validator reads `X-ExecKernel-Api-Version` and `X-ExecKernel-Sdk-Version`. It also reads body `api_version` and `sdk_version`. Contradictory or malformed declarations are input errors. When both versions exist, the compatibility matrix is checked; an incompatible pair produces `EK-VERSION-100`, HTTP 400.

Recognizing a version prefix in the validator does not register a versioned route in the normalizer. The supplied SDK clients do not send these declarations automatically. See [Version compatibility matrix](https://docs.execkernel.org/reference/version-compatibility/).

## Error contract

Core errors include `error.ek_code`, `message`, `severity`, filtered `context`, nullable `hint`, `http` and `trace_id`. The top level also carries `trace_id` and the session ID when available.

| Failure | Code / status |
|---|---|
| Live route/input validation | `EK-INPUT-400` / 400. |
| Incompatible declared SDK/API pair | `EK-VERSION-100` / 400. |

Domain errors retain their code and use the explicit status mapping, or the exception's valid HTTP status. `EK-SYS-*` and `EK-INT-*` are server errors; other throwables map to 500. See [Error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/).

Download the [complete Core HTTP exchanges](https://docs.execkernel.org/examples/reference/core-http-exchanges.json) for live start/next/resume/navigate/delete, errors and replay examples.

## Accepted aliases and legacy forms

- `POST /execkernel/session/navigate` is an alias of next. Its request and response contracts are identical.
- The optional version validator also accepts `X-Api-Version` and `X-Sdk-Version`. Contradictory declarations fail validation.
