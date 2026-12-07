<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/publication-memory-repository.php';

use ExecKernel\Domain\Migration\MigrationSnapshot;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationPlanParser;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use ExecKernel\Infrastructure\Versioning\Pipeline\CompatibilityCheckStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\ConfirmedPublishedGraphRepositoryInterface;
use ExecKernel\Infrastructure\Versioning\Pipeline\EngineRuntimeDryRun;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationDryRunStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationPlanStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\MigrationValidationStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\PublishStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\RollbackPlanStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\SnapshotExportStage;
use ExecKernel\Infrastructure\Versioning\Pipeline\UpgradePipelineRunner;

function publicationPipeline(
    array $source,
    string $planJson,
    ConfirmedPublishedGraphRepositoryInterface $repository,
): UpgradePipelineRunner {
    $mode = CompatibilityMode::STRICT;
    $check = new CompatibilityCheckStage($mode);

    return new UpgradePipelineRunner(
        exportStage: new SnapshotExportStage(snapshot: $source),
        compatibilityCheckStage: $check,
        migratorStage: new MigrationPlanStage(
            migrationContents: $planJson,
            migrationFormat: 'json',
        ),
        validationStage: new MigrationValidationStage(
            $check,
            new MigrationValidator(),
            $mode,
        ),
        rollbackStage: new RollbackPlanStage(),
        dryRunStage: new MigrationDryRunStage(
            mode: $mode,
            smoke: new EngineRuntimeDryRun(
                mode: $mode,
                context: new Context([]),
                timestamp: 1700000000,
                maxSteps: 8,
            ),
        ),
        publishStage: new PublishStage($repository),
        mode: $mode,
    );
}

$source = json_decode(
    file_get_contents(__DIR__ . '/migration-source.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$planJson = file_get_contents(__DIR__ . '/migration-plan.json');
$request = new UpgradeExportRequest('support-request', '1.0.0', '1.1.0');

$repository = new PublicationMemoryRepository();
$result = publicationPipeline($source, $planJson, $repository)->run($request);
$stored = $repository->readPublished('support-request', '1.1.0');
if ($stored === null || $result->rollbackPlan === null) {
    throw new RuntimeException('The expected revision or compensation is missing.');
}

// Check the returned compensation on a separate array; it does not republish.
$compensated = (new MigrationApplier())->apply(
    $result->rollbackPlan,
    $stored->graphSnapshot,
    CompatibilityMode::STRICT,
);
$expectedContent = $source;
$expectedContent['graph_version'] = '1.1.0';

// Separate scenario: a repository stores the candidate and then loses its receipt.
$uncertainRepository = new PublicationMemoryRepository(loseAcknowledgement: true);
$uncertain = false;
try {
    publicationPipeline($source, $planJson, $uncertainRepository)->run($request);
} catch (RuntimeException) {
    $uncertain = true;
}
$observed = $uncertainRepository->readPublished('support-request', '1.1.0');
$plan = (new MigrationPlanParser())->parseString($planJson, 'json');
$expectedSnapshot = (new MigrationApplier())->apply($plan, $source, CompatibilityMode::STRICT);
$expectedSnapshot['graph_version'] = '1.1.0';

echo json_encode([
    'confirmed' => [
        'graph_code' => $result->published->graphCode,
        'graph_version' => $result->published->graphVersion,
        'snapshot_hash' => $result->published->snapshotHash,
        'stored_title_en' => $stored->graphSnapshot['metadata'][0]['title'],
        'compensation_version' => $result->rollbackPlan->version,
        'compensation_bound_to_published_snapshot' => $result->rollbackPlan->sourceSnapshotHash
            === $result->published->snapshotHash,
        'compensation_restores_content_at_target_version' =>
            MigrationSnapshot::content($compensated) === MigrationSnapshot::content($expectedContent),
        'write_attempts' => $repository->writeAttempts,
    ],
    'uncertain' => [
        'pipeline_failed_to_confirm' => $uncertain,
        'revision_found_after_failure' => $observed !== null,
        'stored_snapshot_matches_candidate' => $observed !== null
            && $observed->graphSnapshot === $expectedSnapshot,
        'write_attempts' => $uncertainRepository->writeAttempts,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
