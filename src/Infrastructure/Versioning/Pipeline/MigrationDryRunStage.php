<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\DryRunStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\RuntimeDryRunInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use InvalidArgumentException;

final class MigrationDryRunStage implements DryRunStageInterface
{
    private readonly EngineRuntimeDryRun $smoke;

    public function __construct(
        // Retained for source compatibility; the runner now materializes once.
        MigrationApplier $applier=new MigrationApplier(),
        private readonly MigrationValidator $validator=new MigrationValidator(),
        private readonly CompatibilityMode $mode=CompatibilityMode::LOOSE,
        private readonly ?RuntimeDryRunInterface $runtimeDryRun=null,
        ?EngineRuntimeDryRun $smoke=null,
    ){
        if($runtimeDryRun instanceof NullRuntimeDryRun)
            throw new InvalidArgumentException('A null dry run does not certify execution.');
        $this->smoke=$smoke??new EngineRuntimeDryRun($mode);
    }

    public function dryRun(UpgradeGraphExport $export,?MigrationPlan $plan=null):void
    {
        $export->assertRunnable($plan);
        $this->validator->validateSnapshot($export->graphSnapshot,$this->mode);
        $this->smoke->dryRun($export,$plan);
        // Optional trusted integration hook, never a replacement for smoke.
        $this->runtimeDryRun?->dryRun($export,$plan);
    }
}
