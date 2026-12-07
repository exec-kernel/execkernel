# Changelog

## 0.3.0

- Configurable execution budgets and clearer runtime diagnostics.
- Consistent PHP SDK execution errors and functional HTTP error codes.
- Renamed cycle protection exception to `CycleBreakerViolationException`.
- Complete bilingual template catalogue, rewritten documentation and runnable examples.
- Improved PHP and JavaScript/TypeScript SDK documentation and package metadata.
- Shared navigation across the website, documentation and twelve Showcase demos.
- Simplified Showcase installation using published Docker images; source builds remain available separately.

## 0.2.0

Initial public release of ExecKernel, including the graph engine, SDKs and tools.

- Deterministic graph execution, contextual and temporal rules, terminal outputs and session history.
- Graph loaders, validation, templates, CLI and compatibility resources.
- Local and remote PHP SDKs and a JavaScript SDK with TypeScript declarations.
- Persistence contracts, versioning, replay and observability.
- MIT license and bilingual project introduction.
- Composer-installed CLI uses the consumer autoloader; SDK package contains its runtime sources and declarations.

Package versions are independent of graph, schema, DSL, CLI and wire contract versions.
