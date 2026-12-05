# Third-party notices

ExecKernel own code and documentation are licensed under the [MIT License](LICENSE). Third-party components remain under their respective licenses; this notice does not replace their original license texts or copyright notices.

Dependencies are installed using the package managers, not vendored into this source repository. The lockfiles are the authoritative version and dependency inventories. Keep the original notices when redistributing installed dependencies.

## PHP runtime dependencies

| Package | Version | Declared license |
| --- | --- | --- |
| dragonmantank/cron-expression | v3.6.0 | MIT |
| guzzlehttp/guzzle | 7.17.0 | MIT |
| guzzlehttp/promises | 2.6.2 | MIT |
| guzzlehttp/psr7 | 2.13.6 | MIT |
| open-telemetry/api | 1.7.1 | Apache-2.0 |
| open-telemetry/context | 1.4.0 | Apache-2.0 |
| promphp/prometheus_client_php | v2.14.1 | Apache-2.0 |
| psr/http-client | 1.0.3 | MIT |
| psr/http-factory | 1.1.0 | MIT |
| psr/http-message | 2.0 | MIT |
| psr/log | 3.0.2 | MIT |
| ralouphie/getallheaders | 3.0.3 | MIT |
| symfony/deprecation-contracts | v3.6.0 | MIT |
| symfony/polyfill-ctype | v1.33.0 | MIT |
| symfony/polyfill-php80 | v1.43.0 | MIT |
| symfony/polyfill-php82 | v1.33.0 | MIT |
| symfony/yaml | v7.4.24 | MIT |

## OpenTelemetry PHP

The OpenTelemetry API and Context packages are subtree-split distributions of [OpenTelemetry PHP](https://github.com/open-telemetry/opentelemetry-php), licensed under Apache-2.0. Their locked Composer distributions do not contain the top-level license file from the monorepo. A copy of the upstream license is included in [licenses/OpenTelemetry-PHP-LICENSE.txt](licenses/OpenTelemetry-PHP-LICENSE.txt). The upstream project and package authors retain their rights.

## Development dependencies

The Composer development dependencies are not installed by the production API build. They declare the following licenses: BSD-3-Clause (25), MIT (19). See `composer.lock` for the individual packages.

The JavaScript SDK has no runtime npm dependencies. Its locked development tools and their transitive dependencies declare (MIT OR CC0-1.0) (1), Apache-2.0 (5), BSD-2-Clause (6), BSD-3-Clause (2), ISC (14), MIT (73), Python-2.0 (1). See `Application/sdk/js/package-lock.json` for the individual packages. These tools are not distributed as part of the SDK.

Some development npm distributions provide license information in their README or source headers rather than a separate LICENSE file. Retain the upstream notices and obtain any missing full license text if redistributing those development tools.
