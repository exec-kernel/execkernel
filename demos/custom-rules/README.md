# Custom rules

The full-box laboratory compares a built-in condition and a fixed developer-supplied custom_rule under identical candidate context.

| Edge | Terminal | Conditions |
|---|---|---|
| 101 | 90 — Individual units | None |
| 102 | 91 — Base route | quantity >= 6 |
| 103 | 92 — Full boxes | quantity >= 6 AND custom_rule handler full_boxes, args.box_size = 6 |

The confirmed context starts at quantity=1. Candidates must contain exactly an integer quantity in 1..24. The graph has no terminal outputs. The handler source is installed with the backend, registered by RuleRegistration, and allowlisted by the strict loader. It returns a boolean based on the fixed argument and typed context. No visitor-supplied code, handler names, rule definitions, or args are accepted.

ExecKernel deliberately does not execute custom code in its read-only preview. When quantity is below six, the built-in condition blocks edge 103 before the custom condition. Otherwise the custom trace and edge availability are pending, not an actual pass or failure. An explicit trial navigates edge 103 on a separate, disposable in-memory SDK snapshot. It reports the actual accepted or rejected navigation, never commits the candidate or modifies saved history, and does not replace the preview observation. Real choose independently executes SDK navigation and commits the exact candidate only on success.

The demo uses FiberTimeoutDriver solely for fixed trusted code. It is cooperative/in-process, not preemptive isolation for untrusted code. Its normal driver timeout remains active; the additional engine timing threshold is configurable. No additional services, runtime registry mutations or arbitrary code input.

The interface separates candidate controls, the box illustration, pending preview and the explicit trial. Bilingual activity and source viewers explain the handler and its registration. See [API.md](API.md) and [UI.md](UI.md).

The fixed driver dependencies are loaded during runtime configuration, before any evaluation. This does not execute or cache handler results or alter the stopwatch/budget.

The Showcase PHP-FPM command sets pcre.jit=0 to avoid cold regex JIT compilation overhead. PCRE matching and all driver validation remain enabled. This is a demo-runtime configuration, not a change to the library, CLI, global PHP configuration, or the real rule budget.
