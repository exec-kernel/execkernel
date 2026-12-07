<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\Pipeline\PublishedGraphReference;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Infrastructure\Versioning\Pipeline\ConfirmedPublishedGraphRepositoryInterface;

/**
 * Application example for one synchronous PHP process.
 * A production adapter must enforce atomic create-if-absent in its real store.
 */
final class PublicationMemoryRepository implements ConfirmedPublishedGraphRepositoryInterface
{
    /** @var array<string, UpgradeGraphExport> */
    private array $revisions = [];

    public int $writeAttempts = 0;

    public function __construct(private readonly bool $loseAcknowledgement = false)
    {
    }

    public function publish(
        UpgradeGraphExport $export,
        ?MigrationPlan $plan = null,
    ): PublishedGraphReference {
        ++$this->writeAttempts;
        $key = $export->graphCode . "\0" . $export->versions->graphVersion;
        if (array_key_exists($key, $this->revisions)) {
            throw new RuntimeException('This revision already exists.');
        }

        // Copy the stored value. readPublished() reads this collection.
        $this->revisions[$key] = new UpgradeGraphExport(
            $export->graphCode,
            $export->graphSnapshot,
            $export->versions,
            $export->sourceSnapshotHash,
            $export->appliedMigration,
        );

        // Deliberate demonstration: storage succeeds, but its receipt is lost.
        if ($this->loseAcknowledgement) {
            throw new RuntimeException('Publication receipt lost after write.');
        }

        $stored = $this->revisions[$key];
        return new PublishedGraphReference(
            $stored->graphCode,
            $stored->versions->graphVersion,
            $stored->snapshotHash(),
        );
    }

    public function readPublished(string $graphCode, string $graphVersion): ?UpgradeGraphExport
    {
        return $this->revisions[$graphCode . "\0" . $graphVersion] ?? null;
    }
}
