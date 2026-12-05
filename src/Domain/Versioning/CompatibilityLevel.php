<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

enum CompatibilityLevel: string
{
    case COMPATIBLE = 'compatible';
    case WARNING = 'warning';
    case INCOMPATIBLE = 'incompatible';

    public function isCompatible(): bool
    {
        return $this === self::COMPATIBLE;
    }

    public function isWarning(): bool
    {
        return $this === self::WARNING;
    }

    public function isIncompatible(): bool
    {
        return $this === self::INCOMPATIBLE;
    }
}
