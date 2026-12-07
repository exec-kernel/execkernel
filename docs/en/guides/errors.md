---
title: "Errors and recovery"
description: "React to rejected choices and uncertain saves."
---

Not every choice succeeds. An old browser tab, a changed value or a finished session can all lead to a rejection. A definite engine rejection does not return an accepted transition state. Keep the original state; if a save or HTTP response was lost, first recover the confirmed session.

## Know what happened

| Exception (`ExecKernel\Exception\...`) | Code | Meaning | What to do |
| --- | --- | --- | --- |
| `ForbiddenEdgeException` | `EK-SEC-NAV-002` | Blocked by condition evaluation | Check `rule` and `reason`, refresh options |
| `InvalidEdgeException` | `EK-SEC-NAV-001` | The edge does not belong to this node | Reload the current step |
| `TerminalNodeTransitionException` | `EK-STATE-004` | The session already finished | Show the result |
| `CycleBreakerViolationException` | `EK-SEC-CYC-001` | The edge was already used | Offer another route |

## Handle a blocked choice

Using the delivery example and [engine.php](https://docs.execkernel.org/examples/guides/engine.php) from [Sessions and context](sessions-and-context.md), let's ask for home delivery when it is not available. Save [blocked-choice.php](https://docs.execkernel.org/examples/guides/blocked-choice.php) beside that script:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

try {
    $state = $engine->choose($graph, $state, 20, 'en')->state;
} catch (ForbiddenEdgeException $e) {
    echo $e->rule, ' / ', $e->reason, PHP_EOL;
}
```

```text
context_value / context_value_failed
```

Run `php blocked-choice.php`. Check the code and reason before writing your message. A normal false condition is different from an execution failure: sandbox errors, exhausted budgets and other technical problems have their own codes. Do not tell the user to change valid data because a rule could not execute.

These are the engine's exceptions. The PHP SDK exposes `ExecKernelException::code()` and maps execution errors to neutral SDK exceptions, including `ExecKernelExecutionException` and `ExecKernelInvalidStateException`. JavaScript exposes `ExecKernelError.ekCode`. Use the EK code rather than parsing the diagnostic message.

The standalone HTTP API retains recognized functional codes in its error envelope. For example:

| Result | HTTP status | Code |
| --- | ---: | --- |
| Invalid edge | 400 | `EK-SEC-NAV-001` |
| Blocked condition | 403 | `EK-SEC-NAV-002` |
| Session not found | 404 | `EK-SESSION-001` |
| Reused edge | 409 | `EK-SEC-CYC-001` |
| Already terminal | 409 | `EK-STATE-004` |

A missing session may have been removed by the store's expiry policy. Explicit engine expiry is a separate 410 response (`EK-TIME-002`). Unexpected internal errors are reported as `EK-ENGINE-500` with a safe message; keep the trace ID for diagnosis. See the [HTTP quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/) and [error reference](https://docs.execkernel.org/reference/error-codes-exceptions/).

## When you cannot tell

A failure while saving or replying is different: the new state may already be stored. Instead of sending the edge again, load the session, `resume()` it and decide from its confirmed position. A timed-out transport does not prove a failed write. Configure bounded transport timeouts and retry policies; avoid automatically retrying uncertain mutations. See [Concurrent requests](concurrency.md) for conditional writes. Remember that this recovers the session only. Emails, payments or other actions your application performed need their own checks.
