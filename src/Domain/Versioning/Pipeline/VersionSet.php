<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

final class VersionSet
{
    public function __construct(
        public readonly string $engineVersion,
        public readonly ?string $graphVersion = null,
        public readonly ?string $dslVersion = null,
        public readonly ?string $schemaVersion = null,
        public readonly ?string $editorVersion = null,
        public readonly ?string $sdkVersion = null,
        public readonly ?string $apiVersion = null,
    ) {
    }
}
