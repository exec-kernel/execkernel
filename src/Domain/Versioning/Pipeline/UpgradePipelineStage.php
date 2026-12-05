<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

enum UpgradePipelineStage: string
{
    case EXPORT = 'export';
    case CHECK = 'check';
    case MIGRATOR = 'migrator';
    case VALIDATE = 'validate';
    case ROLLBACK = 'rollback';
    case DRY_RUN = 'dry-run';
    case PUBLISH = 'publish';
}
