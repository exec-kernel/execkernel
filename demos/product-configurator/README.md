# Product Configurator

[Español](README.es.md)

See [functional design](DESIGN.md), [graph](graphs/product-configurator.v1.json) and [catalog](fixtures/catalog.v1.json). The graph design is verified with the installed local PHP RC2 SDK. The persistent backend and batch candidate preview are implemented; see [API contract](API.md). The Vector Workstations frontend consumes the real backend: workload and budget selection, per-category candidate availability and projected prices, explicit confirmation and continuation, GPU reconsideration, committed build summary, EN/ES and read-only inspector. See [acceptance checks and reproducible builds](QA.md). All applications start together; see [Showcase instructions](../README.md).
