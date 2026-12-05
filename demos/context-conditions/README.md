# Context and conditions

A minimal decision laboratory demonstrates the built-in context_value rule and the difference between confirmed context and a candidate. The fixed, strictly loaded graph has root 10 and three terminal nodes:

| Edge | Terminal | Conditions |
|---|---|---|
| 101 | 90 — Basic | None |
| 102 | 91 — Advanced | score >= 10 |
| 103 | 92 — Bonus | score >= 20 AND bonus == true, in that order |

The initial context is score=0, bonus=false. A candidate is a complete pair: an integer score in 0..30 and a Boolean bonus. Routes are not mutually exclusive; the engine determines availability, not the visitor's choice. Three conditions use the actual RC2 context_value built-in; no custom, temporal, or external rules. No terminal output.

The candidate preview is an actual read-only RC2 engine projection using contextUpdates. It evaluates a candidate without moving the node, changing revision/history, or persisting the candidate. A failed condition may short-circuit evaluation; an omitted subsequent trace is not a failed condition. The diagnostic is evidence from the engine, not a second evaluator.

Choosing an edge sends the full validated candidate and current run revision to the SDK. Actual navigation evaluates the conditions again and atomically persists the new context and node only on success. A rejected or failed transition leaves the saved snapshot unchanged. Reset creates a new run with initial values.

The interface provides candidate controls, a confirmed/candidate comparison, engine diagnostics, a live graph and explanatory activity. Source viewers show the fixed graph and the code used by the demo. See [API.md](API.md) and [UI.md](UI.md).
