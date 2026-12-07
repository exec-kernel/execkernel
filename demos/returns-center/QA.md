# Returns Center — acceptance examination

[Español](QA.es.md)

Evergreen is a fictional shop. The installed local PHP SDK executes the strictly validated returns-center revision 1.0.0 graph using synthetic fixtures and an explicitly displayed fixed simulation clock. No real refund, shipment, reservation, repair or human review occurs.

## Reproducible cases

| Order / line | Reason | Expected outcome by selecting available edges |
|---|---|---|
| RC-1042 / headphones | Ordinary | Return or replacement |
| RC-1042 / headphones | Defect | Replacement, repair or review |
| RC-1042 / keyboard | Ordinary | Return; replacement blocked |
| RC-1042 / keyboard | Defect | Manual review |
| RC-1031 / kettle | Ordinary | Late, ineligible |
| RC-1028 / backpack | Ordinary | Exception review |
| RC-1040 / mug | Ordinary | Restricted, ineligible |
| RC-1015 / monitor | Defect | Repair or review; replacement blocked |
| RC-1003 / hub | Defect | Late issue review |

The graph is the only eligibility authority. Candidate preview does not commit context; inspector reads committed state. Business copy explains observed reasons, using specific language only for single-condition edges of revision 1.0.0 and generic wording otherwise. Raw reasons remain in the inspector.

## Test execution

From demos after preparing the verified artifacts and images: SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout. It starts four services, tests both SDKs, graph design, fault injection, HTTP, browser flows and restart, then cleans its own disposable project. Browser scenarios cover all terminal outcomes and graph edges, language, recovery without replay, expiry handling, keyboard, 320/390 px viewports and dialogs. Axe checks selected states with WCAG A/AA and 2.1 A/AA tags; not a comprehensive manual accessibility audit or certification. The UI expiry response is simulated; the actual service TTL is tested using an isolated test clock.

## Limits

One case per workspace, one-hour real TTL, opportunistic cleanup, local application lock. Confirmed reset clears only the visitor's case. No distributed guarantee or cross-store atomicity. The default deployment binds the gateway to loopback; configure its public origin explicitly when using a different reachable address.
