<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Migration\MigrationValidatorInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityCheckStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Domain\Versioning\Pipeline\ValidationStageInterface;
use InvalidArgumentException;

final class MigrationValidationStage implements ValidationStageInterface
{
    public function __construct(
        private readonly CompatibilityCheckStageInterface $compatibilityCheck,
        private readonly MigrationValidatorInterface $validator,
        private readonly CompatibilityMode $mode,
    ) {
    }

    public function checkCompatibility(UpgradeGraphExport $export): void
    {
        $this->compatibilityCheck->checkCompatibility($export);
    }

    public function validate(UpgradeGraphExport $export, ?MigrationPlan $plan = null): void
    {
        if ($plan === null) {
            if($export->appliedMigration===null)throw new InvalidArgumentException('Se requiere un plan de migración para validar el upgrade.');
            $export->assertEnvelope();
            (new \ExecKernel\Infrastructure\Migration\MigrationValidator())->validateSnapshot($export->graphSnapshot,$this->mode);
            return;
        }

        $this->validator->validate($plan, $export->graphSnapshot, $this->mode);
    }
}
