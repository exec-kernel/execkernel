<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;

final class UpgradePipelineResult
{
    /**
     * @param CompatibilityWarning[] $warnings
     */
    public function __construct(
        public readonly PublishedGraphReference $published,
        public readonly ?MigrationPlan $rollbackPlan,
        public readonly array $warnings = [],
    ) {
    }
}
