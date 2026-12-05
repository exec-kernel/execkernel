<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\Pipeline\CompatibilityCheckStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\DryRunStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\ExportStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\MigratorStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\PublishStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\RollbackStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradePipelineContract;
use ExecKernel\Domain\Versioning\Pipeline\UpgradePipelineStage;
use ExecKernel\Domain\Versioning\Pipeline\ValidationStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\VersionCompatibilityCheckInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class UpgradePipelineContractTest extends TestCase
{
    public function testPipelineStagesAreOrdered(): void
    {
        self::assertSame(
            [
                UpgradePipelineStage::EXPORT,
                UpgradePipelineStage::CHECK,
                UpgradePipelineStage::MIGRATOR,
                UpgradePipelineStage::VALIDATE,
                UpgradePipelineStage::ROLLBACK,
                UpgradePipelineStage::DRY_RUN,
                UpgradePipelineStage::PUBLISH,
            ],
            UpgradePipelineContract::stages()
        );
    }

    public function testPipelineStageInterfacesAreDeclared(): void
    {
        self::assertSame(
            [
                UpgradePipelineStage::EXPORT->value => ExportStageInterface::class,
                UpgradePipelineStage::CHECK->value => CompatibilityCheckStageInterface::class,
                UpgradePipelineStage::MIGRATOR->value => MigratorStageInterface::class,
                UpgradePipelineStage::VALIDATE->value => ValidationStageInterface::class,
                UpgradePipelineStage::ROLLBACK->value => RollbackStageInterface::class,
                UpgradePipelineStage::DRY_RUN->value => DryRunStageInterface::class,
                UpgradePipelineStage::PUBLISH->value => PublishStageInterface::class,
            ],
            UpgradePipelineContract::stageInterfaces()
        );
    }

    public function testVersionCheckpointsAreDeclared(): void
    {
        self::assertSame(
            [
                UpgradePipelineStage::CHECK,
                UpgradePipelineStage::VALIDATE,
            ],
            UpgradePipelineContract::versionCheckpoints()
        );
    }

    public function testVersionCheckpointsImplementCompatibilityChecks(): void
    {
        self::assertTrue(is_subclass_of(CompatibilityCheckStageInterface::class, VersionCompatibilityCheckInterface::class));
        self::assertTrue(is_subclass_of(ValidationStageInterface::class, VersionCompatibilityCheckInterface::class));
    }
}
