<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

interface GraphSnapshotProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $graphCode, ?string $graphVersion = null): array;
}
