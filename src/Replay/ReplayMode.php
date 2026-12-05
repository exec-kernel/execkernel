<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

enum ReplayMode: string
{
    case STRICT = 'strict';
    case REEVALUATION = 'reeval';

    public function isStrict(): bool
    {
        return $this === self::STRICT;
    }
}
