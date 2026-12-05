<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

interface MigratorStageInterface
{
    public function plan(UpgradeGraphExport $export): MigrationPlan;
}
