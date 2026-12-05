<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

interface ValidationStageInterface extends VersionCompatibilityCheckInterface
{
    public function validate(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void;
}
