<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use DateTimeImmutable;
use DateTimeZone;

final class FixedTimeProvider implements TimeProvider
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public static function fromTimestamp(int $timestamp, string $timezone = 'UTC'): self
    {
        $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timezone));

        return new self($date);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
