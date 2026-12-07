---
title: "Versioning graphs"
description: "Change a process while sessions are in progress."
---

Sooner or later you will change a graph that people are using. The [delivery graph](../getting-started/first-graph.md) can have multiple revisions without changing its identity. A session remembers which graph, `graph_version` and `dsl_version` it started with, and the engine refuses to continue it with a different revision (`VersionCompatibilityException`, `EK-GRAPH-060`).

So treat a published version as immutable: give each change a new version number and keep the old definition while sessions still need it. Silently editing a file without changing its version defeats this check.

## Your options

1. **Keep using the original graph** for existing sessions, and the new one for new sessions. This is the simplest and safest.
2. **Upgrade a session** to a version you have reviewed.

## Upgrading a session

You decide which jumps are allowed by writing a policy. Save [VersionsReviewedUpgrade.php](https://docs.execkernel.org/examples/guides/VersionsReviewedUpgrade.php) beside `vendor/`; it accepts a single source version and a single target graph:

```php
<?php
declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\SessionVersionMismatch;
use ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;

/** The application supplies the exact target Graph it has reviewed. */
final class VersionsReviewedUpgrade implements SessionVersionUpgradePolicyInterface
{
    public function __construct(
        private readonly string $sourceVersion,
        private readonly Graph $target,
    ) {
    }

    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
    {
        if ($mismatch->graph !== $this->target
            || $mismatch->state->graphCode !== $this->target->graphCode
            || $mismatch->sessionGraphVersion !== $this->sourceVersion
            || $mismatch->sessionDslVersion !== $this->target->dslVersion
            || $this->target->graphVersion === null) {
            return SessionVersionUpgradeDecision::block('No reviewed upgrade for this session.');
        }

        $data = $mismatch->state->toArray();
        $data['graph_version'] = $this->target->graphVersion;

        return SessionVersionUpgradeDecision::allow(state: SessionState::fromArray($data));
    }
}
```

Download [delivery-v1.json](https://docs.execkernel.org/examples/guides/delivery-v1.json) and [delivery-v2.json](https://docs.execkernel.org/examples/guides/delivery-v2.json) beside the policy. They share the code `delivery-options`, with the same IDs and rules and a revised collection title. Both declare DSL and schema version `1.0`; their graph versions are `1.0.0` and `1.1.0`. Keep them separate from a code-keyed catalogue that expects only one file per graph code.

Save [upgrade-delivery.php](https://docs.execkernel.org/examples/guides/upgrade-delivery.php) in the same directory:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/VersionsReviewedUpgrade.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/delivery-v1.json');
$new = $loader->load(__DIR__ . '/delivery-v2.json');

$engine = (new ExecKernelFactory())->build(
    versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $new),
);

$state = $engine->start($old, 'en', new Context([]))->state;
$state = $engine->choose($new, $state, 10, 'en')->state;

echo $state->toArray()['graph_version'], PHP_EOL;
```

```text
1.1.0
```

Run `php upgrade-delivery.php`. The upgrade only happens on `choose()`, never on a read, and the session's history must still be compatible with the new graph. A policy must review the meaning of the target as well as its IDs; matching versions alone do not prove compatibility. Save the returned state with a [conditional write](concurrency.md).

## Version numbers that confuse

The graph's compatibility check uses an engine version that defaults to `1.0.0` and has no entry for major `0`. It is **not** the package version (`{{CORE_VERSION}}`), so do not pass the package version there. Graph, DSL, schema, package and runtime/model compatibility versions have distinct jobs. See the [version compatibility matrix](https://docs.execkernel.org/reference/version-compatibility/).

## Migrating definitions

If you want reviewable changes, `execkernel migrate` produces and applies plans against a graph definition, with rollback plans where the change can be reversed (see the [publishing graph changes guide](https://docs.execkernel.org/production/publishing-changes/)). Migrations change graphs, not stored sessions.
