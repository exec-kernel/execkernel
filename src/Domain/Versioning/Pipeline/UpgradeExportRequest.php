<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

final class UpgradeExportRequest
{
    public function __construct(
        public readonly string $graphCode,
        public readonly ?string $graphVersion = null,
        public readonly ?string $targetGraphVersion = null,
    ) {
    }
}
