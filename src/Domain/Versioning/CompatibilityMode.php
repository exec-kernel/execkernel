<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

enum CompatibilityMode: string
{
    case LOOSE = 'loose';
    case STRICT = 'strict';

    public function isStrict(): bool
    {
        return $this === self::STRICT;
    }
}
