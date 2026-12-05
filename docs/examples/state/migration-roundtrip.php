<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Migration\MigrationSnapshot;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationPlanParser;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use ExecKernel\Infrastructure\Migration\RollbackPlanBuilder;

$source = json_decode(
    file_get_contents(__DIR__ . '/migration-source.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$plan = (new MigrationPlanParser())->parseFile(__DIR__ . '/migration-plan.json');
$mode = CompatibilityMode::STRICT;

// Validate without changing the source. apply() repeats validation.
(new MigrationValidator())->validate($plan, $source, $mode);
$applier = new MigrationApplier();
$candidate = $applier->apply($plan, $source, $mode);

$rollback = (new RollbackPlanBuilder())->build(
    plan: $plan,
    graphSnapshot: $source,
    rollbackVersion: '1.0.0-mig.002',
    mode: $mode,
);
$restored = $applier->apply($rollback, $candidate, $mode);

$titles = static function (array $snapshot): array {
    $result = [];
    foreach ($snapshot['metadata'] as $row) {
        if ($row['node_id'] === 10) {
            $result[$row['lang']] = $row['title'];
        }
    }
    return $result;
};

// A plan reviewed for one snapshot must not silently run on a changed source.
$drifted = $source;
$drifted['metadata'][0]['title'] = 'Changed by another editor';
$driftRejected = false;
try {
    $applier->apply($plan, $drifted, $mode);
} catch (InvalidArgumentException) {
    $driftRejected = true;
}

echo json_encode([
    'graph' => $source['graph_code'],
    'title_before' => $titles($source),
    'title_after' => $titles($candidate),
    'title_restored' => $titles($restored),
    'content_restored' => MigrationSnapshot::content($restored)
        === MigrationSnapshot::content($source),
    'snapshot_identical' => $restored === $source,
    'compensation_bound_to_candidate' => $rollback->sourceSnapshotHash
        === MigrationSnapshot::hash($candidate),
    'ledger' => $restored['applied_migrations'],
    'changed_source_rejected' => $driftRejected,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
