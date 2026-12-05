<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Repository;

/** Read-only source of a complete graph definition, not an executable Graph. */
interface GraphRepositoryInterface
{
    /**
     * Return the normalized ArrayGraphLoader payload for a single, consistent
     * graph snapshot. Never return partial data or perform navigation.
     * String codes are canonical; integer IDs are adapter identities.
     *
     * @return array<string, mixed>
     */
    public function fetch(string|int $graphCode): array;
}
