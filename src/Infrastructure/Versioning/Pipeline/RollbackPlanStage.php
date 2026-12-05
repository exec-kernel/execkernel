<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\RollbackStageInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Infrastructure\Migration\RollbackPlanBuilder;
use InvalidArgumentException;

final class RollbackPlanStage implements RollbackStageInterface
{
    public function __construct(
        private readonly RollbackPlanBuilder $builder = new RollbackPlanBuilder(),
    ) {
    }

    public function buildRollbackPlan(UpgradeGraphExport $export, ?MigrationPlan $plan = null): ?MigrationPlan
    {
        if ($plan === null || $plan->actions === []) {
            return null;
        }

        $rollbackVersion = $this->resolveRollbackVersion($plan, $export->graphSnapshot);

        return $this->builder->build($plan, $export->graphSnapshot, $rollbackVersion);
    }

    /**
     * @param array<string, mixed> $graphSnapshot
     */
    private function resolveRollbackVersion(MigrationPlan $plan, array $graphSnapshot): string
    {
        if (!preg_match('/^(?<base>\\d+\\.\\d+\\.\\d+)-mig\\.(?<counter>\\d+)$/', $plan->version, $matches)) {
            throw new InvalidArgumentException('La versión de migración debe seguir el formato X.Y.Z-mig.N.');
        }

        $base = $matches['base'];
        $maxCounter = \ExecKernel\Domain\Migration\MigrationVersion::parts($plan->version)[3];
        $counterWidth = strlen($matches['counter']);

        $applied = $graphSnapshot['applied_migrations'] ?? null;
        if (is_array($applied)) {
            $pattern = sprintf('/^%s-mig\\.(\\d+)$/', preg_quote($base, '/'));
            foreach ($applied as $version) {
                if (!is_string($version)) {
                    continue;
                }
                if (preg_match($pattern, $version, $match)) {
                    $maxCounter = max($maxCounter, \ExecKernel\Domain\Migration\MigrationVersion::parts($version)[3]);
                    $counterWidth = max($counterWidth, strlen($match[1]));
                }
            }
        }

        if($maxCounter===PHP_INT_MAX)throw new InvalidArgumentException('Contador de rollback agotado.');
        $nextCounter = $maxCounter + 1;

        return sprintf('%s-mig.%0' . $counterWidth . 'd', $base, $nextCounter);
    }
}
