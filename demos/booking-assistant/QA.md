# Milepost Motorworks — acceptance

[Español](QA.es.md) · [Design](DESIGN.md) · [BFF contract](API.md) · [Frontend](UI.md)

## Acceptance criteria

- Exercise the nine non-expiry-close edges and confirmed/cancelled terminals in six complete routes through actual UI controls. Compare the traversed IDs and persisted history with the real SDK inspection catalog.
- Prepare four independent sessions through UI at nodes 10/20/30/40. Let their real windows elapse concurrently; assert changed availability, unchanged revision/context/history, zero automatic POSTs, then explicitly close through each corresponding edge into terminal 91. Together 13/13 edges and 3/3 terminals. Do not adjust clocks, common TTL or graph.
- Preserve 86399/86400 lead boundary, UTC agenda, candidate separation, bounded reselection, rejection without state mutation, persistence and localization. Informational countdown display capped at 02:00 with inclusive engine boundary unchanged; up to three spaced reads at expiry if not confirmed yet. Never navigate or enable actions based on local clock arithmetic.
- Lost responses before/after writes, exact candidate reconciliation, uncertain operation stays locked across generic read failure/reload, reset with verified changed workspace and unknown-start acknowledgement. Missing cookie: reject mutation, explicitly renew workspace, preserve prior session. Separate check-booking-ttl.sh verifies actual API storage TTL with disposable project override; distinguish storage disappearance from business expiry.
- Spanish keyboard at 320px: focus-only skip link, selection/start/day/time, confirmation, cancellation Escape without mutation, inspector/focus restoration, terminal without horizontal overflow. Full-page captures must not reveal the unfocused skip link.
- Axe WCAG 2 A/AA and 2.1 A/AA on nine representative views: services, unoffered candidate, rejected candidate, review, cancel dialog, inspector state, Spanish terminal, Spanish mobile calendar and elapsed window before closure. No disabled rules or excluded elements. Partial automated check, not a WCAG certification or exhaustive manual audit.
- Common four-container checks, both actual SDKs, all regressions, restart persistence and cross-app reset. Clean up test projects.

## Reproduce

From demos, after preparing the release as described in [RELEASE.md](../RELEASE.md):

```bash
SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout
bash infrastructure/scripts/check-booking-ttl.sh /path/to/api-checkout
```

Run sequentially: each uses a disposable four-container project, loopback gateway and removes test resources afterwards. Second script sets API store TTL=10s only via temporary override. Set SHOWCASE_SCREENSHOT_DIR outside the repository to retain screenshots/axe JSON. E2E paces operations/reads to honor actual rate limits.

Focused test within an already-running test Showcase on port 14330:

```bash
cd infrastructure/testing
SHOWCASE_TEST_URL=http://127.0.0.1:14330 npx playwright test tests/booking-ui.spec.ts
```

Coverage writes only via UI; BFF reads serve as persisted-state oracle. Controlled failure injection is test-only. No production fault switches or adjustable clocks.

## Limits

Synthetic agenda, no actual bookings, payment, personal data or inventory exclusion. No remote preview/replay or distributed atomicity. EK-SEC-NAV-002 does not identify a specific failed predicate. Tab interlock and durable backend, not a distributed lock. Store TTL, session age and lead requirement are distinct. Acceptance is not publication/deployment authorization.
