<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\RuntimeDryRunInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;

final class NullRuntimeDryRun implements RuntimeDryRunInterface
{
    public function dryRun(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
    {
    }
}
