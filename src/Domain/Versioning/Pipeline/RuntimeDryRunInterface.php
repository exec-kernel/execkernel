<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

interface RuntimeDryRunInterface
{
    public function dryRun(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void;
}
