<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

interface ExportStageInterface
{
    public function export(UpgradeExportRequest $request): UpgradeGraphExport;
}
