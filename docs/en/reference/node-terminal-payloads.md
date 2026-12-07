---
title: "Node and terminal payloads"
description: "Look up presentation payload fields, edge availability, selected languages, terminal outputs and extension limits."
---

Standard Core presentation payloads are discriminated by `type: "node" | "terminal"`. The [PHP SDK](https://docs.execkernel.org/reference/php-sdk/), [JavaScript SDK](https://docs.execkernel.org/reference/javascript-sdk/) and [HTTP API](https://docs.execkernel.org/reference/http-api-endpoints/) have separate enclosing contracts.

## Shared fields and variant discriminator

The standard builder emits all fields listed for its variant, including nullable keys. `edges` belongs only to a node payload; `outputs` belongs only to a terminal payload.

| Field | Type | Meaning and default |
|---|---|---|
| `type` | `"node"` or `"terminal"` | Selects the payload variant. Use it to recognise completion; an output list may be empty. |
| `node_id` | Integer | Current node ID. |
| `title` | String | Selected metadata title; `""` when no metadata is available. |
| `subtitle` | String or null | Selected subtitle; null when absent. |
| `description` | String or null | Selected description; null when absent. |
| `extras` | JSON object/array or null | Selected metadata extras; null when absent. |
| `edges` | Array of edge records | Node variant only. Outgoing choices in graph order, including blocked ones. |
| `outputs` | Array of output records | Terminal variant only. Selected outputs in declaration order; `[]` is valid. |

The default payload does not contain the whole graph, condition operands, session context, navigation history or an HTTP session identifier. Those are different contracts. For the meaning of presentation metadata, see [Payloads and presentation](https://docs.execkernel.org/guides/application-integration/).

## Node payload and edge fields

| Field in `edges[]` | Type | Contract |
|---|---|---|
| `id` | Integer | Choice ID to submit to `choose()`. |
| `from`, `to` | Integers | Origin and destination node IDs. |
| `labels` | Array of selected label records | Normally one label, or `[]` if none exists. It is not the list of all translations. |
| `enabled` | Boolean | False for `blocked`; true for `available` and `pending`. |
| `disabled_reason` | String or null | Machine-readable blocking reason when blocked; otherwise null. |
| `availability` | `"available"`, `"pending"`, `"blocked"` | Result of the engine's read-only availability observation. |

Each selected label has three fields:

| Field in `labels[]` | Type | Meaning |
|---|---|---|
| `text` | String | Text your application can display for the choice. |
| `description` | String or null | Optional description. |
| `extras` | JSON object/array or null | Application data declared on the selected label. |

Labels omit `edge_id` and `lang`; the enclosing edge and selected language supply those identities.

### Availability values

| `availability` | `enabled` | `disabled_reason` | Interpretation |
|---|---|---|---|
| `available` | true | null | The current read-only checks passed. |
| `pending` | true | null | At least one check is deferred, normally a registered custom or external rule. Actual choice must execute it. |
| `blocked` | false | Reason string | A known check prevents the choice, such as a false condition, a navigation restriction or session expiry. |

`enabled: true` includes pending checks. Blocked choices remain present; `disabled_reason` is a diagnostic token, e.g. `context_value_failed`, `time_window_blocked`, `condition_evaluation_error`.

`PayloadBuilder` without `EdgeAvailability` observations emits pending edges; it does not evaluate conditions. Engine calls obtain observations and recheck on choice. See [Conditions and availability](https://docs.execkernel.org/guides/conditions/).

Inspecting an expired session at a decision node can return blocked choices with `session_expired`. A terminal has no choices to mark, so an expired terminal inspection is rejected instead of returning its outputs.

### Node example

Complete node payload: review node 7, with edge 71 blocked because `ready` is false.

```json
{
  "type": "node",
  "node_id": 7,
  "title": "Review",
  "subtitle": null,
  "description": "Check the information before confirming.",
  "extras": {
    "screen": "review"
  },
  "edges": [
    {
      "id": 71,
      "from": 7,
      "to": 8,
      "labels": [
        {
          "text": "Confirm",
          "description": null,
          "extras": {
            "icon": "check"
          }
        }
      ],
      "enabled": false,
      "disabled_reason": "context_value_failed",
      "availability": "blocked"
    }
  ]
}
```

[Download node-en.json](https://docs.execkernel.org/examples/reference/payload-node-terminal/node-en.json).

## Terminal payload and output fields

| Field in `outputs[]` | Standard type and presence | Meaning |
|---|---|---|
| `type` | Required string | Built-in or registered output type. |
| `url` | String or null, always emitted | Destination for types that use one. |
| `label` | String or null, always emitted | Optional action text. A declared string must be nonblank. |
| `open_behavior` | String or null, always emitted | Application-defined opening preference. No built-in list of values. |
| `lang` | String or null, always emitted | Output language; null marks a language-neutral output. |
| `content` | String or null, always emitted | Display content for types that use it. |

The standard returned output omits its graph-definition `node_id`; the enclosing terminal already identifies the node.

| Built-in type | Required nonempty string data | Intended application use |
|---|---|---|
| `content` | `content` | Display content. |
| `url` | `url` | Offer a link. |
| `redirect` | `url` | Navigate when the application chooses to apply that result. |
| `mixed` | `content` and `url` | Present content and a related destination together. |

The core neither renders outputs nor follows URLs. Built-in URL validation requires a nonempty string, not a URI scheme. Rendering and navigation policy belong to the application.

### Terminal example

Complete terminal payload after edge 71 reaches terminal 8 with `ready: true`: English content plus a neutral URL.

```json
{
  "type": "terminal",
  "node_id": 8,
  "title": "Confirmed",
  "subtitle": null,
  "description": null,
  "extras": null,
  "outputs": [
    {
      "type": "content",
      "url": null,
      "label": null,
      "open_behavior": null,
      "lang": "en",
      "content": "Your confirmation is ready."
    },
    {
      "type": "url",
      "url": "https://example.org/confirmation",
      "label": "Open / Abrir",
      "open_behavior": "same_tab",
      "lang": null,
      "content": null
    }
  ]
}
```

[Download terminal-en.json](https://docs.execkernel.org/examples/reference/payload-node-terminal/terminal-en.json). `same_tab` is application-defined, not an engine enum.

## Language selection

The engine first checks that the requested language is permitted by the graph and its security policy. Fallback does not bypass this check. Once the request is allowed, presentation is selected as follows:

| Data | Selection scope | Fallback order |
|---|---|---|
| Node metadata | One metadata record for the current node | Requested language, graph default language, first available language, then empty/null presentation. |
| Edge label | One label for each individual edge | Requested language, graph default language, first available language, then `labels: []`. |
| Terminal outputs | One localized group for the terminal | Requested-language group, default-language group, first localized group. Language-neutral outputs are included alongside it. |

A selected record is used as a whole. A missing subtitle is not filled from another metadata language. Likewise, if a Spanish output group has content but no URL, the engine does not add an English URL to complete it. Include a language-neutral output when it should accompany every selected group.

Output selection preserves original declaration order, including neutral outputs interleaved with localized ones. Metadata and labels do not emit a selected-language field; outputs retain their own `lang`. The graph's first available language is based on stored record order, so it is a fallback, not an automatic translation service.

## Sanitization and extension data

The default `NoopPayloadSanitizer` leaves presentation unchanged. A supplied `PayloadSanitizerInterface` receives node `title`, `subtitle`, `description` and the selected label arrays. It does not process the top-level metadata `extras` or terminal output records. Treat these field boundaries explicitly when implementing a presentation sanitizer.

Metadata and label `extras` preserve declarative application data. A registered terminal type adds a validator, not arbitrary fields to `TerminalOutput`.

An output hook can customize presentation and add declarative extension data. The application and extension must agree on those additional fields. The engine enforces these boundaries after hooks:

- The payload must retain the actual `type` and `node_id`.
- A terminal cannot contain `edges`; a decision node cannot receive `outputs`.
- Every retained edge must be a distinct real choice with its original `from` and `to`.
- Availability fields are restored from the engine's observations; a hook cannot make a blocked edge available.
- Hook-provided terminal outputs must form a list and pass the output registry and field checks.
- The final payload, including extensions, must fit the size budget.

Hooks may filter or reorder valid edges. Additional presentation fields belong to the extension contract. See [Plugin contracts](https://docs.execkernel.org/reference/plugin-extension-contracts/).

### Optional debug data

When debug is requested and a `DebugPayloadBuilder` is configured, the engine adds `debug.edges`. This is an observation extension, not a change to the normal availability fields.

| Debug edge field | Type / meaning |
|---|---|
| `edge_id` | Integer choice ID. |
| `allowed` | true for available, false for blocked, null for pending. This nullable field is in debug, not the normal edge record. |
| `availability` | Same three availability values. |
| `conditions` | List of observations containing `rule`, `result` (`pass`, `fail`, `pending`), and optional `reason`/`ek_code`. |
| `blocked` | Null, or an object with `type`, `rule`, `reason`, `ek_code`, `context`. |
| `pending_reason` | String or null, such as `evaluation_deferred`. |

Default debug strips rule operands and condition contexts. Blocked context is normally empty; session-expiry diagnostics can retain selected operational timestamps and limits. `DebugPayloadBuilder(includeContext: true)` explicitly enables fuller details for trusted tooling. [Error codes and exceptions](https://docs.execkernel.org/reference/error-codes-exceptions/) describes the related diagnostic boundaries.

## Size and failure contract

| Payload | Maximum encoded size |
|---|---|
| Node | 65,536 bytes (64 KiB) |
| Terminal | 131,072 bytes (128 KiB) |

The core counts the bytes of `json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`. Equality with the limit is accepted; a larger result raises `PayloadTooLargeException`. The engine checks again after output hooks and debug extension, so their data counts too. It rejects rather than truncating the payload.

These limits apply to the presentation payload, not the entire HTTP envelope. Language policy, revision mismatch and invalid extensions can also reject payload creation.
