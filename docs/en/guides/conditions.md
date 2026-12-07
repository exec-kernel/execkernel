---
title: "Conditions and availability"
description: "Control which edges can be taken and explain it in your interface."
---

In the [delivery graph](../getting-started/first-graph.md), home delivery is only available when the application supplies `delivery_available: true`. Conditions are how a graph says "this path is only open if...". Each one is attached to an edge, and when an edge has several, all of them must pass.

## What your interface sees

As you saw when [previewing a session](sessions-and-context.md), every outgoing edge in a node payload reports its availability, so you can decide what to show before the user clicks:

| `availability` | `enabled` | Meaning |
| --- | --- | --- |
| `available` | `true` | The preview checks passed |
| `blocked` | `false` | Something prevents it; see `disabled_reason` |
| `pending` | `true` | The decision is deferred, typically to a custom rule that runs on choose |

Note that `pending` edges are also `enabled`: offering an attempt is not the same as confirming it. A technical problem or a cycle can also make an edge blocked. And even an `available` edge is checked again when chosen, because data or time may have changed in between. Treat the payload as a good hint and the result of `choose()` as the answer.

## Rules about data

`context_value` compares a value in the context. Suppose the delivery option also requires a standard or priority service. Add a second condition to edge `20`:

```json
{
  "edge_id": 20,
  "rule": "context_value",
  "params": {
    "key": "service_level",
    "operator": "in",
    "value": ["standard", "priority"]
  }
}
```

Both conditions must pass. Comparisons are strict about types, and a missing key does not satisfy an equality. Pass trusted values from your application when choosing the edge, not the raw form. See [Sessions and context](sessions-and-context.md) for how proposed values are merged.

## Rules about the route

Sometimes what matters is where the session has been. Imagine a preparation flow where the user must visit a checklist before finishing. `visited_node` takes a `node_id`, and `selected_edge` takes the `edge_id` of an earlier choice. Their flags, `must_be_visited` and `must_be_used`, default to `true`; set them to `false` to require absence.

These rules check presence only, not order or number of times. The root node counts as visited, and the edge being requested is not yet part of history.

Try [history-review.json](https://docs.execkernel.org/examples/guides/history-review.json) with [history-review.php](https://docs.execkernel.org/examples/guides/history-review.php). Save both beside `vendor/` and run `php history-review.php`. The request-preparation example compares the guided and quick routes: finishing requires visiting checklist node `20`, whereas the guidance recap requires having taken edge `201`. Both routes can visit the checklist; only one has that edge in its history.

As a rule of thumb, use context for facts that can change and history for requirements about the path. Validating input and authorising users remain your application's job.

See the [built-in rule parameters](https://docs.execkernel.org/reference/rules-condition-parameters/) for the full operator list. Next, explore [time conditions](time-conditions.md), [cycles](cycles.md) and [errors](errors.md).
