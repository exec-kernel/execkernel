# Product Configurator — acceptance

[Español](QA.es.md) · [Design](DESIGN.md) · [API](API.md)

Vector Workstations is fictional. The installed local PHP SDK runs the product-configurator v1.0.0 graph. Synthetic components, prices and workload requirements are not real hardware recommendations. No order, payment, stock or shipping.

## Reproducible browser paths

| Workload / budget | CPU / board / RAM / GPU / PSU | Final action | EUR total |
|---|---|---|---:|
| Virtualization 1000 | L4 / L4 / DDR4 64 / 8 / 650 | Within budget (601) | 1000 |
| Virtualization 1000 | L4 / L4 / DDR4 64 / 12 / 650 | Accept excess (602) | 1170 |
| Video 1500 | A5 / A5 / DDR5 64 / 16 / 850 | GPU 12 (702), finish 801 | 1450 |
| AI 1500 | A5 / A5 / DDR5 32 / 16 / 850 | Keep (704), accept excess 802 | 1650 |
| Development 1000 | L4 / L4 / DDR4 32 / 12 / 650 | GPU 8 (701), finish 801 | 920 |
| Development 2200 | A5 / A5 / DDR5 32 / 8 / 850 | GPU 16 (703), finish 801 | 1650 |

Confirm each component and its real continuation. The browser acceptance test compares the union of actual traversed edges with all 39 inspected graph edges, and verifies both terminals. The eight SDK paths also verify 119 previews and 88 rejections without writes. Only the engine decides availability. UI text describes the reported context_value_failed constraint family for graph revision 1.0.0; unknown reasons receive generic wording. No duplicated predicates or invented specific cause. The inspector displays committed state only.

## UI and recovery

Batch preview at a common revision; projected and committed price remain separate. Mobile summary shows total and balance, with expandable saved parts and candidate detail near confirmation. One GPU reconsideration; other selected parts remain unchanged.

Non-secret tab-local sessionStorage intent is saved before mutation; uncertainty survives reload of the same tab. Backend remains the authority; not a cross-tab/distributed lock or guarantee after clearing storage. Never automatically retry a mutation. Ambiguous reset needs verified workspace identity change or explicit reset; an empty read does not prove success. Reported workspace expiration requires explicit renewal; reading alone does not unlock actions. UI loss/expiry tests simulate HTTP errors; separate isolated store tests verify actual persistence/TTL.

## Test execution

From demos after preparing the artifacts and images: SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout. Runs graph and storage faults, HTTP API, browser coverage, restart/isolation of four containers and all Showcase regressions. Keyboard, 320/390 px viewports, seven representative axe WCAG 2/2.1 A/AA checks. Automated accessibility checks are not full manual certification. Disposable test resources only; historical deployment untouched.
