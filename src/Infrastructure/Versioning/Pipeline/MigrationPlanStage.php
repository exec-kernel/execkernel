<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\MigratorStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Infrastructure\Migration\MigrationPlanParser;
use InvalidArgumentException;

final class MigrationPlanStage implements MigratorStageInterface
{
    public function __construct(
        private readonly MigrationPlanParser $parser = new MigrationPlanParser(),
        private readonly ?string $migrationPath = null,
        private readonly ?string $migrationContents = null,
        private readonly ?string $migrationFormat = null,
    ) {
    }

    public function plan(UpgradeGraphExport $export): MigrationPlan
    {
        if ($this->migrationPath !== null) {
            return $this->parsePath($this->migrationPath);
        }

        if ($this->migrationContents !== null) {
            return $this->parser->parseString($this->migrationContents, $this->migrationFormat);
        }

        throw new InvalidArgumentException('No se proporcionó un plan de migración para el pipeline.');
    }

    private function parsePath(string $path): MigrationPlan
    {
        return $this->parser->parseFile($path);
    }
}
