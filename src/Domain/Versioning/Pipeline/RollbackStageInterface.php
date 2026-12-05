<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

interface RollbackStageInterface
{
    public function buildRollbackPlan(UpgradeGraphExport $export, ?MigrationPlan $plan = null): ?MigrationPlan;
}
