<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;

interface PublishedGraphRepositoryInterface
{
    public function publish(UpgradeGraphExport $export, ?MigrationPlan $plan = null): PublishedGraphReference;
}
