<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;

/**
 * Consumer-owned repository: publish must create an immutable revision
 * atomically if absent, and return its actual snapshot hash. Readback
 * must observe the stored revision, not echo the input.
 */
interface ConfirmedPublishedGraphRepositoryInterface extends PublishedGraphRepositoryInterface
{
    public function readPublished(string $graphCode,string $graphVersion):?UpgradeGraphExport;
}
