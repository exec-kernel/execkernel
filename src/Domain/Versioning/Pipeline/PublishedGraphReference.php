<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

final class PublishedGraphReference
{
    public function __construct(
        public readonly string $graphCode,
        public readonly string $graphVersion,
        public readonly ?string $snapshotHash = null,
    ) {
    }
}
