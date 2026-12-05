<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;

interface TimeProvider
{
    public function now(): DateTimeImmutable;
}
