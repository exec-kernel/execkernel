<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

final class UpgradePipelineContract
{
    /**
     * @return UpgradePipelineStage[]
     */
    public static function stages(): array
    {
        return [
            UpgradePipelineStage::EXPORT,
            UpgradePipelineStage::CHECK,
            UpgradePipelineStage::MIGRATOR,
            UpgradePipelineStage::VALIDATE,
            UpgradePipelineStage::ROLLBACK,
            UpgradePipelineStage::DRY_RUN,
            UpgradePipelineStage::PUBLISH,
        ];
    }

    /**
     * @return UpgradePipelineStage[]
     */
    public static function versionCheckpoints(): array
    {
        return [
            UpgradePipelineStage::CHECK,
            UpgradePipelineStage::VALIDATE,
        ];
    }

    /**
     * @return array<string, class-string>
     */
    public static function stageInterfaces(): array
    {
        return [
            UpgradePipelineStage::EXPORT->value => ExportStageInterface::class,
            UpgradePipelineStage::CHECK->value => CompatibilityCheckStageInterface::class,
            UpgradePipelineStage::MIGRATOR->value => MigratorStageInterface::class,
            UpgradePipelineStage::VALIDATE->value => ValidationStageInterface::class,
            UpgradePipelineStage::ROLLBACK->value => RollbackStageInterface::class,
            UpgradePipelineStage::DRY_RUN->value => DryRunStageInterface::class,
            UpgradePipelineStage::PUBLISH->value => PublishStageInterface::class,
        ];
    }
}
