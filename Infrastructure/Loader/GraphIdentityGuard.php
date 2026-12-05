<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Exception\LoaderInvalidArrayException;

/** Identity check for a named local lookup, distinct from an explicit file import. */
final class GraphIdentityGuard
{
    public static function assertMatches(string|int $expected, mixed $code, mixed $id): void
    {
        $actual = is_int($expected) ? $id : $code;
        if ($actual !== $expected) {
            throw new LoaderInvalidArrayException(['reason' => 'graph_identity_mismatch', 'expected' => $expected]);
        }
    }
}
