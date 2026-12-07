# Technical Support Assistant — acceptance

[Español](QA.es.md) · [Design](DESIGN.md) · [API](API.md)

Northline Connect is fictional. The installed JS SDK calls the private API; the strict technical-support graph v1.0.0 runs seven reproducible scenarios. No actual network measurement, device change or ticket submission occurs.

| Scenario | Confirmed edges | Result |
|---|---|---|
| Laptop loses Wi-Fi | 101,201,211,501 | Restored |
| Websites fail to load | 101,202,401,411,501 | Restored |
| Home network offline | 102,302,321,501 | Restored |
| Operator incident | 102,301,311 | Incident identified |
| Persistent device | 101,201,211,502,203 | 201 blocked on revisit; escalated |
| Persistent network | 102,302,321,503,304 | 302 blocked on revisit; escalated |
| DNS responds normally | 102,303,402,501 | Restored |
| Persistent device (alternate) | 101,201,211,504 | Direct escalation |

Only actual payload availability authorizes selections. SDK tests attempt both reused edges and confirm EK-SEC-CYC-001 without mutation. Diagnostic observations derive from confirmed history, never live device status. The mobile diagnostic panel is expandable.

## Recovery

BFF durable SQLite intents remain the authority. Before sending a mutation, the frontend additionally records a non-secret intent in sessionStorage: public workspace ID, operation and case/revision fingerprint. Uncertainty survives reload of the same tab. Unchanged state does not prove a start/next failed; an empty case does not prove reset succeeded. A validated reset acknowledgement or changed workspace identity clears the tab interlock. If recording an intent fails, no mutation is sent. This is a UX interlock, not a distributed or cross-tab lock or authorization mechanism; clearing storage or closing the tab may lose it.

Unknown remote start IDs require explicit acknowledgement before reset; the 20 uncertain starts per volume safety cap, one-hour real workspace TTL and opportunistic cleanup remain. No automatic mutation retry or global orphan GC guarantee.

## Test execution

From demos after preparing the verified artifacts and images, run SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /path/to/api-checkout. It checks the real HTTP SDK (8 scenarios, 19 edges, 3 terminals), isolated transport failures, BFF API, UI, restart/isolation and all four containers. UI scenarios cover all edges, both cycles, locale, reload, browser response uncertainty via Playwright interception, keyboard and 320/390 px viewports. Axe checks six representative views with WCAG 2/2.1 A/AA tags; not comprehensive manual accessibility certification. Real SDK transport loss is tested separately against the actual API.
