<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Time;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Engine\TimeProvider;

final class SystemTimeProvider implements TimeProvider
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
