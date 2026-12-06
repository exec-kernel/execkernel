# Technical Support Assistant — functional design

[Español](DESIGN.es.md)

## Scope

Fictional telecom help desk (proposed Northline Connect brand). All device, Wi-Fi, router, operator and DNS observations are synthetic scenario facts. No live diagnostics, network changes, real tickets or human response promises. React calls the Fastify BFF; the installed RC2 JavaScript SDK calls the independent private HTTP API. No new runtime service. See the Spanish design for detailed screen and edge tables.

## Fixtures and graph

Seven bilingual scenarios in fixtures/scenarios.v1.json: Wi-Fi reconnection, failed DNS then refresh, offline router restart, operator incident, persistent device issue, persistent network issue, successful DNS test. Backend selects six trusted scalar facts and scenario_id from the fixture; client cannot submit arbitrary context. Scope device/network, wifi_connected, operator_incident, router_online, dns_ok and connection_restored. Fixed observations make simulations reproducible; the UI must not present future checks as already performed or facts as actual visitor measurements.

Graph technical-support, id 62001, revision 1.0.0, strict validation, 12 nodes, 19 edges, three terminal results: restored (90), operator incident (92), escalated (93). Start 10 -> 20 device or 30 network; 20 -> 21 reconnect, 40 DNS or 93 escalation; 30 -> 31 incident, 32 restart, 40 DNS or 93 escalation; 21/32 -> 50 verify; 31 -> 92; 40 -> 41 refresh or 50; 41 -> 50; 50 -> 90, 20, 30 or 93. Context conditions are engine-owned. The user confirms actual available edges.

Cycle Breaker: in persistent-device/network scenarios verification allows revisiting 20/30. Previously used 201/302 cannot be reused; the motor reports blocked/cycle_blocked, and a direct retry is rejected with public HTTP EK-SEC-CYC-001. The alternate escalation edge remains available. Revisiting a node is not forbidden; the engine does not itself guarantee termination. UI must not duplicate this rule or fake history.

## UX

Distinct telecom identity: blue/white sans-serif, guided support conversation, compact diagnostic signals, transcript, responsive single-column mobile. Show only performed checks based on committed graph history. Choose a scenario by symptoms; show actual edge labels and availability, explain observed blocks, separate inspector with committed graph, state, context/history and result. No auto-navigation, fake chat agent, real external actions or generic Returns layout. Terminal summary, explicit reset and bilingual text.

## Backend contract

The implemented endpoints, payloads and recovery rules are documented in [API.md](API.md).

## Checks

Reproducible scenarios and validation commands are maintained in [QA.md](QA.md).
