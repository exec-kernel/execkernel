<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Migration;

use ExecKernel\Domain\Versioning\CompatibilityMode;

interface MigrationValidatorInterface
{
    /**
     * @param array<string, mixed> $graphSnapshot
     */
    public function validate(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): void;
}
