<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

interface VersionCompatibilityCheckInterface
{
    public function checkCompatibility(UpgradeGraphExport $export): void;
}
