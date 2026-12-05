<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\Pipeline\CompatibilityCheckStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\CompatibilityWarningProviderInterface;
use ExecKernel\Domain\Versioning\Pipeline\DryRunStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\ExportStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\MigratorStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\PublishStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\RollbackStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Domain\Versioning\Pipeline\UpgradePipelineContract;
use ExecKernel\Domain\Versioning\Pipeline\UpgradePipelineResult;
use ExecKernel\Domain\Versioning\Pipeline\UpgradePipelineStage;
use ExecKernel\Domain\Versioning\Pipeline\ValidationStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\VersionCompatibilityCheckInterface;
use RuntimeException;
use InvalidArgumentException;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Migration\MigrationSnapshot;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\VersionNumber;
use ExecKernel\Domain\Versioning\Pipeline\VersionSet;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationValidator;

final class UpgradePipelineRunner
{
    public function __construct(
        private readonly ExportStageInterface $exportStage,
        private readonly CompatibilityCheckStageInterface $compatibilityCheckStage,
        private readonly MigratorStageInterface $migratorStage,
        private readonly ValidationStageInterface $validationStage,
        private readonly RollbackStageInterface $rollbackStage,
        private readonly DryRunStageInterface $dryRunStage,
        private readonly PublishStageInterface $publishStage,
        private readonly CompatibilityMode $mode=CompatibilityMode::LOOSE,
    ) {
    }

    public function run(UpgradeExportRequest $request): UpgradePipelineResult
    {
        $export = null;
        $candidate = null;
        $applied = null;
        $plan = null;
        $rollbackPlan = null;
        $published = null;
        $warnings = [];

        foreach (UpgradePipelineContract::stages() as $stage) {
            switch ($stage) {
                case UpgradePipelineStage::EXPORT:
                    $export = $this->exportStage->export($request);
                    $export->assertEnvelope();
                    if($export->graphCode!==$request->graphCode
                        ||($request->graphVersion!==null&&$export->versions->graphVersion!==$request->graphVersion))
                        throw new InvalidArgumentException('Export no coincide con la revisión solicitada.');
                    break;
                case UpgradePipelineStage::CHECK:
                    $export = $this->requireExport($export, $stage);
                    $this->runCompatibilityCheckpoint($stage, $this->compatibilityCheckStage, $export, $warnings);
                    break;
                case UpgradePipelineStage::MIGRATOR:
                    $export = $this->requireExport($export, $stage);
                    $plan = $this->migratorStage->plan($export);
                    break;
                case UpgradePipelineStage::VALIDATE:
                    $export = $this->requireExport($export, $stage);
                    $this->runCompatibilityCheckpoint($stage, $this->validationStage, $export, $warnings);
                    $this->validationStage->validate($export, $plan);
                    if(!$plan instanceof MigrationPlan)throw new InvalidArgumentException('Plan de migración ausente.');
                    UpgradeGraphExport::assertRuntimeActions($plan);
                    $target=$request->targetGraphVersion;
                    $from=VersionNumber::semver($export->versions->graphVersion);
                    $to=$target===null?null:VersionNumber::semver($target);
                    if($from===null||$to===null||$to<=$from)
                        throw new InvalidArgumentException('Se requiere una revisión de destino explícita y posterior.');
                    // All later stages receive the same immutable candidate,
                    // not the source and not a separately applied plan.
                    $applied=(new MigrationApplier())->apply($plan,$export->graphSnapshot,$this->mode);
                    $snapshot=$applied;
                    $snapshot['graph_version']=$target;
                    $v=$export->versions;
                    $candidate=new UpgradeGraphExport($export->graphCode,$snapshot,
                        new VersionSet($v->engineVersion,$target,$v->dslVersion,$v->schemaVersion,
                            $v->editorVersion,$v->sdkVersion,$v->apiVersion),
                        $export->snapshotHash(),$plan->version);
                    $candidate->assertRunnable($plan);
                    (new MigrationValidator())->validateSnapshot($candidate->graphSnapshot,$this->mode);
                    $this->runCompatibilityCheckpoint($stage,$this->validationStage,$candidate,$warnings);
                    // The built-in validation stage accepts a materialized
                    // snapshot in addition to its existing plan contract.
                    $this->validationStage->validate($candidate,null);
                    break;
                case UpgradePipelineStage::ROLLBACK:
                    $export = $this->requireExport($export, $stage);
                    $rollbackPlan = $this->rollbackStage->buildRollbackPlan($export, $plan);
                    if($rollbackPlan!==null){
                        if($rollbackPlan->sourceSnapshotHash!==MigrationSnapshot::hash($applied))
                            throw new InvalidArgumentException('Compensación no vinculada al artefacto forward.');
                        // Rebind only after verifying that the sole envelope
                        // change was the explicit target graph revision.
                        $rollbackPlan=new MigrationPlan($rollbackPlan->version,$rollbackPlan->author,
                            $rollbackPlan->description,$rollbackPlan->actions,$candidate->snapshotHash());
                        $restored=(new MigrationApplier())->apply($rollbackPlan,$candidate->graphSnapshot,$this->mode);
                        $expected=$export->graphSnapshot;
                        $expected['graph_version']=$candidate->versions->graphVersion;
                        if(MigrationSnapshot::content($restored)!==MigrationSnapshot::content($expected))
                            throw new InvalidArgumentException('Compensación del candidato no es fiel.');
                    }
                    break;
                case UpgradePipelineStage::DRY_RUN:
                    $export = $this->requireExport($export, $stage);
                    $this->dryRunStage->dryRun($this->requireExport($candidate,$stage), $plan);
                    break;
                case UpgradePipelineStage::PUBLISH:
                    $export = $this->requireExport($export, $stage);
                    $candidate=$this->requireExport($candidate,$stage);
                    $published = $this->publishStage->publish($candidate, $plan);
                    if($published->graphCode!==$candidate->graphCode
                        ||$published->graphVersion!==$candidate->versions->graphVersion
                        ||$published->snapshotHash!==$candidate->snapshotHash())
                        throw new RuntimeException('Publicación no confirmada para el candidato exacto.');
                    break;
            }
        }

        if ($published === null) {
            throw new RuntimeException('Upgrade pipeline did not publish a graph reference.');
        }

        $unique=[];
        foreach($warnings as $warning)$unique[serialize($warning)]=$warning;
        return new UpgradePipelineResult($published, $rollbackPlan, array_values($unique));
    }

    private function requireExport(?UpgradeGraphExport $export, UpgradePipelineStage $stage): UpgradeGraphExport
    {
        if ($export === null) {
            throw new RuntimeException(sprintf('Export stage must run before %s.', $stage->value));
        }

        return $export;
    }

    private function runCompatibilityCheckpoint(
        UpgradePipelineStage $stage,
        VersionCompatibilityCheckInterface $handler,
        UpgradeGraphExport $export,
        array &$warnings,
    ): void {
        if (!in_array($stage, UpgradePipelineContract::versionCheckpoints(), true)) {
            return;
        }

        $handler->checkCompatibility($export);

        if ($handler instanceof CompatibilityWarningProviderInterface) {
            $warnings = array_merge($warnings, $handler->warnings());
        }
    }
}
