# Changelog

## 0.3.0

### Engine and PHP SDK

- Make wall-clock execution thresholds configurable through `PerformanceBudget`: custom rules, rule evaluation, navigation and overall operations. Unset thresholds are disabled; measurement, sandbox isolation and structural limits remain in place.
- Use English runtime diagnostics and preserve functional error codes across the HTTP boundary.
- Map execution failures consistently in the PHP SDK, including invalid execution state, whether the engine is used locally or over HTTP.
- Complete the bilingual template catalogue and starter examples.

### Documentation and SDK distribution

- Rework English and Spanish guides, reference pages and executable examples, with dedicated PHP and JavaScript/TypeScript SDK documentation.
- Improve package descriptions, keywords and links. The JavaScript/TypeScript SDK distribution includes updated bilingual usage documentation; its runtime source and TypeScript declarations are unchanged from 0.2.0.

### Showcase

- Unify navigation and public presentation across the website, documentation and twelve demos.
- Run the complete Showcase from published images using Docker Compose, without building images or preparing package archives on the host. Source builds remain available through an explicit build overlay.
- Derive release metadata, image references, dependency pins and visible version labels from independent Core, API, SDK and Showcase versions.

### Upgrade notes

- Review explicit execution budget settings if you relied on the previous fixed timing thresholds.
- Update code that catches `RaulCycleException` to use `CycleBreakerViolationException`.
- Review PHP SDK exception handling: execution failures that formerly mapped to `ExecKernelRemoteErrorException` can now map to `ExecKernelExecutionException` or `ExecKernelInvalidStateException`.
- Use the matching API release and review its changelog for changes to HTTP error codes, rate limiting, metrics and demo activation.

## 0.2.0

Initial public release of ExecKernel, including the graph engine, SDKs and tools.

- Deterministic graph execution, contextual and temporal rules, terminal outputs and session history.
- Graph loaders, validation, templates, CLI and compatibility resources.
- Local and remote PHP SDKs and a JavaScript SDK with TypeScript declarations.
- Persistence contracts, versioning, replay and observability.
- MIT license and bilingual project introduction.
- Composer-installed CLI uses the consumer autoloader; SDK package contains its runtime sources and declarations.

Package versions are independent of graph, schema, DSL, CLI and wire contract versions.
