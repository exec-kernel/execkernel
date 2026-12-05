<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning\Pipeline;

interface CompatibilityWarningProviderInterface
{
    /**
     * @return CompatibilityWarning[]
     */
    public function warnings(): array;
}
