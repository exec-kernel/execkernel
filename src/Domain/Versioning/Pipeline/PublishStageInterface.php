<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

interface PublishStageInterface
{
    public function publish(UpgradeGraphExport $export, ?MigrationPlan $plan = null): PublishedGraphReference;
}
