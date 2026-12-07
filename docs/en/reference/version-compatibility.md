---
title: "Version compatibility matrix"
description: "Package constraints, numeric compatibility policies and the combinations exercised by the current integration examples."
---

Package releases, numeric model compatibility, graph revisions and protocol declarations are separate version domains.

## Version domains

| Version | Where it appears | Interpretation |
| --- | --- | --- |
| Package release | Composer/npm metadata | Distribution identifier, including a prerelease such as `0.2.0-rc.2`. |
| Engine/model compatibility version | Loader/importer model policy | Numeric `major.minor.patch`, default commonly `1.0.0`; not inferred from distribution release. |
| Plugin compatibility engine version | `PluginRegistry(engineVersion: …)` | Explicit comparison input for manifest requirements; defaults to `1.0.0`, not detected from installed package. See [Plugin contracts](https://docs.execkernel.org/reference/plugin-extension-contracts/). |
| `graphVersion` / `graph_version` | Graph and session | Graph revision. Runtime restoration compares it with the session's recorded revision; the optional version-validation rule also checks its syntax and engine major. |
| `schemaVersion` / `schema_version` | Graph definition | Numeric model version for the graph schema. |
| `dslVersion` / `dsl_version` | Graph and session | Numeric model version for FlowDSL and a recorded revision used by session compatibility. |
| Condition `version` | Declarative condition | Optional numeric rule contract version. |
| SDK/API declaration | Core HTTP middleware request | SDK `major.minor.patch` and normalized API major such as `v1`. |
| Template `version` | Template manifest | `v1`, `v1.2` or `v1.2.3`; see the [template schema](https://docs.execkernel.org/guides/graph-tools/). |

`VersionNumber::semver` accepts exactly three nonnegative numeric components. `VersionNumber::model` accepts two or three and returns the major/minor pair. Components reject leading zeros except `0` and values outside the PHP integer range. These numeric parsers do not accept prerelease/build suffixes. A valid package identifier such as `0.2.0-rc.2` is therefore not a valid engine-policy input.

`VersionNumber::api` normalizes an API major with an optional `v` prefix, case-insensitively, and trims surrounding ASCII spaces: `" V2 "` becomes `"v2"`. It does not interpret `1.2` as API `v1`.

## Distribution compatibility

| Component | Declaration |
| --- | --- |
| Core PHP package | `execkernel/execkernel: {{CORE_VERSION}}`; PHP `^8.2`. |
| Standalone API | API version `{{API_VERSION}}`; PHP `^8.2`; exact core dependency `execkernel/execkernel: {{CORE_VERSION}}`. |
| PHP SDK | Included in Core; not an independently versioned Composer package. |
| JavaScript SDK | `@execkernel/sdk`, version `{{JS_SDK_VERSION}}`, CommonJS, `index.js` and `index.d.ts`. No Node `engines` range declared. |
| Fetch transport | Global `fetch` or supplied `fetchImpl`. |

These declarations are not a browser or PHP-version test matrix. The API and web deployment images are released together; keep their tags aligned.

**Stability (0.x):** minor releases may deliberately change the public contract; patch releases are intended to be compatible. Use the minor series you have tested and commit lock files. See [Installation](https://docs.execkernel.org/getting-started/installation/) and the [changelog](https://github.com/exec-kernel/execkernel/blob/main/CHANGELOG.md).

## Bundled engine/model policy

`resources/versioning/EXECKERNEL_VERSION_MATRIX.json` is read by `CompatibilityMatrixLoader`. Download the [matrix JSON](https://docs.execkernel.org/examples/reference/version-compatibility-matrix.json) to inspect the exact declaration.

Configured policy majors, not tested distribution releases:

| Engine major | Model major 1 | Model major 2 | Model major 3 | Model major 4 |
| --- | --- | --- | --- | --- |
| `1` | compatible | warning, subject to minor limit | incompatible | incompatible |
| `2` | compatible | compatible | warning | incompatible |
| `3` | warning | compatible | compatible | warning |

For engine major `1` with model major `2`, model minors through `3` retain `warning`; minors greater than `3` are `incompatible`. A missing pair or negative numeric argument is incompatible.

`CompatibilityMatrix::modelCompatibility(int $engineMajor, int $modelMajor, int $modelMinor): CompatibilityLevel` applies that lookup and minor override:

```php
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

$matrix = new CompatibilityMatrix(new CompatibilityMatrixLoader());

$matrix->modelCompatibility(1, 2, 3)->value; // "warning"
$matrix->modelCompatibility(1, 2, 4)->value; // "incompatible"
```

This is a policy lookup; loading also requires the remaining validation checks.

### How graph validation uses the policy

`VersionCompatibilityRule(engineVersion, mode, …)` checks graph, schema and DSL versions.

| Input or result | `LOOSE` | `STRICT` |
| --- | --- | --- |
| Missing graph/schema/DSL version | Missing field is tolerated. | Required version failure. |
| Invalid engine version | Rejected. | Rejected. |
| Present nonnumeric graph version | Warning: compatibility not verified. | Rejected. |
| Numeric graph version with a different engine major | Rejected. | Rejected. |
| Present malformed schema/DSL model version | Rejected. | Rejected. |
| Model policy `compatible` | Accepted by this rule. | Accepted by this rule. |
| Model policy `warning` | Warning recorded. | Rejected as invalid graph structure. |
| Model policy `incompatible` | Rejected. | Rejected. |

Version failures use `VersionCompatibilityException`, code `EK-GRAPH-060`. A model warning rejected in strict mode uses `InvalidGraphStructureException`, `EK-SEC-LOD-001`. Other loader boundaries can wrap validation failures with their own context.

Structural `strict` and version `compatibilityMode` are independent. See [Versioning graphs](https://docs.execkernel.org/guides/versioning/).

## Editor/model policy

`EditorModelCompatibilityMatrix` reads this separate declared policy:

| Editor major | Model major 1 | Model major 2 | Model major 3 |
| --- | --- | --- | --- |
| `1` | compatible | compatible, subject to minor limit | incompatible |
| `2` | compatible | compatible | compatible |
| `3` | warning | compatible | compatible |

Editor 1 / model 2 permits minor 0 only. Missing pairs or negative arguments are incompatible. This is policy data, not a released editor or tested combination.

## SDK/API declaration policy

`SdkApiCompatibilityMatrix` declares:

| SDK major | Supported API declarations |
| --- | --- |
| `1` | `v1` |
| `2` | `v1`, `v2` |
| Other | Empty list |

The core's `SdkApiCompatibilityValidator` is used by [ExecKernelHttpMiddleware](https://docs.execkernel.org/reference/core-http-replay-middleware/). It reads API declarations from `X-ExecKernel-Api-Version`, `X-Api-Version`, `api_version` and a recognized leading version segment in the path. SDK declarations come from `X-ExecKernel-Sdk-Version`, `X-Sdk-Version` and `sdk_version`.

Conflicting aliases and malformed declarations fail input validation. The matrix comparison runs only when both API and SDK versions are present. A valid isolated declaration is not a complete compatibility check. An unsupported pair raises `SdkApiCompatibilityException` with `EK-VERSION-100` and the supported API list.

The SDKs do not send these declarations or perform this matrix check automatically. The standalone API does not install the validator. A detected path version is not a routing alias.

## Rule versions and session revisions

`RuleVersionCompatibilityRule` allows major `1` for the built-in rules listed in [Rules and condition parameters](https://docs.execkernel.org/reference/rules-condition-parameters/). A missing version skips this check. A supplied version must have three numeric components; unknown rule types or unsupported majors fail with `EK-GRAPH-060`. The `custom` alias is normalized to `custom_rule` by this rule.

A session records the graph and DSL revisions with which it was created. Runtime compatibility compares those revisions with the supplied graph and consults a configured `SessionVersionUpgradePolicyInterface` when appropriate. A compatible model-matrix cell does not make different session revisions interchangeable, and an upgrade decision does not publish or persist a new graph automatically.

Version labels alone do not establish compatibility. For graph/session changes, see [Versioning graphs](https://docs.execkernel.org/guides/versioning/) and [Migration plan](https://docs.execkernel.org/reference/migration-plan/).
