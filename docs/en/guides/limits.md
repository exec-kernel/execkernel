---
title: "Limits and circuit breakers"
description: "Understand the execution budgets and what happens when they are exceeded."
---

ExecKernel can reject work that exceeds an elapsed-time threshold or a structural size limit. A circuit breaker addresses a different problem: repeated failures of a custom handler. These controls help you handle technical failures separately from a normal business decision.

## Configure time budgets

The four runtime duration thresholds are optional. All are disabled by default; elapsed time is still measured. Configure the limits that fit your integration when building the engine:

```php
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    performanceBudget: new PerformanceBudget(
        customRuleMaxMs: 100.0,
        ruleMaxMs: 150.0,
        navigationMaxMs: 300.0,
        operationMaxMs: 500.0,
    ),
);
```

These numbers are examples, not recommendations. Every threshold accepts a positive finite duration in milliseconds, or `null` to disable it.

| Work | Setting | Error code |
| --- | --- | --- |
| Whole calculation (`start`, `choose`, `resume`, `getPayload`) | `operationMaxMs` | `EK-PERF-001` |
| Navigation inside `choose` | `navigationMaxMs` | `EK-PERF-001` |
| One evaluated condition | `ruleMaxMs` | `EK-RULE-004` |
| One `custom_rule` condition | `customRuleMaxMs` | `EK-PERF-002` |

These scopes overlap: a choice includes navigation, conditions and payload construction. A sandbox call includes process startup and communication in the rule's elapsed duration. The checks run at execution boundaries; they do not interrupt blocked PHP code. A driver timeout is independent. Freezing the evaluation clock, as in [Time conditions](time-conditions.md), does not freeze the stopwatch.

Using the handler mechanism from [Custom rules](custom-rules.md), [budget-rule-probe.php](https://docs.execkernel.org/examples/guides/budget-rule-probe.php) simulates two durations against a configured 2 ms budget. Save it beside `vendor/` and run `php budget-rule-probe.php`.

| Simulated duration | Result |
| ---: | --- |
| 1.5 ms | Accepted |
| 2.5 ms | `EK-PERF-002`; original node unchanged |

The example uses test doubles, not a real timing benchmark. To configure a production API deployment, use its corresponding environment settings; see [configuration and limits](https://docs.execkernel.org/reference/configuration-defaults-limits/).

## Persistence timeout

The `TimeoutAwareSessionStore` wrapper has a separate threshold, `maxDurationMs`, which defaults to 20 ms when the wrapper is used. It accepts a positive finite number or `null`. It can report `EK-PERSIST-003` for a slow read or an unconfirmed save. A write or deletion already acknowledged by the inner store remains confirmed; the wrapper cannot undo it. Inspect the persistence result and recover uncertain writes rather than treating every timeout as a rejected choice.

## Size limits

An edge accepts up to 32 conditions and a context up to 128 top-level entries. A node payload may take 64 KiB as JSON, and a terminal payload 128 KiB.

## Circuit breaker

By default, three handler execution failures within 60 seconds open that handler's circuit. While open, the handler is not called, attempts raise `RuleCircuitOpenException` (`EK-RULE-006`) and previews show the edge as blocked. After the window, a real attempt can probe the handler again. Exceptions during evaluation and applicable rule-budget overruns count as failures; either normal boolean result clears accumulated failures. A missing handler detected before execution does not count.

The circuit lives in the runtime's evaluator in memory. PHP workers do not share it. A different circuit policy requires configuring the evaluator with a `RuleCircuitBreaker`; the factory does not expose a circuit-configuration option. External plugin rules are not automatically wrapped in this custom-handler circuit.

## Responding to a limit

Treat these errors as technical problems, not as a "no" for the user. Keep the state you had. If the failure happened while saving, check what was actually stored before retrying, as described in [errors](errors.md).
