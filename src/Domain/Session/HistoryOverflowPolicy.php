<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

enum HistoryOverflowPolicy: string
{
    case PRESERVE = 'preserve';
    /** @deprecated Legacy serialized marker; never truncate history. */
    case TRUNCATE = 'truncate';
    case REJECT = 'reject';

    public function isTruncate(): bool
    {
        return $this === self::TRUNCATE;
    }

    public function isReject(): bool
    {
        return $this === self::REJECT;
    }
}
