<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Domain\Versioning\Pipeline\VersionSet;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use ExecKernel\Infrastructure\Versioning\Pipeline\RollbackPlanStage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class RollbackPlanStageTest extends TestCase
{
    public function testRollbackPlanStageBuildsValidRollbackPlan(): void
    {
        $snapshot = $this->baseSnapshot();

        $plan = new MigrationPlan(
            version: '1.0.0-mig.013',
            author: 'example.author',
            description: 'Agregar FAQ',
            actions: [
                [
                    'type' => MigrationAction::ADD_NODE,
                    'nodeId' => 3,
                    'metadata' => [
                        'title' => ['es' => 'FAQ'],
                    ],
                    'is_terminal' => true,
                ],
                [
                    'type' => MigrationAction::ADD_EDGE,
                    'edgeId' => 11,
                    'from' => 1,
                    'to' => 3,
                    'labels' => ['es' => 'Ir a FAQ'],
                ],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $snapshot, CompatibilityMode::LOOSE);

        $export = new UpgradeGraphExport(
            graphCode: 'demo_flow',
            graphSnapshot: $snapshot,
            versions: new VersionSet(
                engineVersion: '1.0.0',
                graphVersion: '1.0.0',
                dslVersion: '1.0',
                schemaVersion: '1.0',
            ),
        );

        $stage = new RollbackPlanStage();
        $rollbackPlan = $stage->buildRollbackPlan($export, $plan);

        self::assertNotNull($rollbackPlan);
        self::assertSame('1.0.0-mig.014', $rollbackPlan->version);

        $validator = new MigrationValidator();
        $validator->validate($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($snapshot, $rolledBack);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSnapshot(): array
    {
        return [
            'graph_code' => 'demo_flow',
            'engine_version' => '1.0.0',
            'graph_version' => '1.0.0',
            'dsl_version' => '1.0',
            'schema_version' => '1.0',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [],
            'metadata' => [],
            'outputs' => [],
            'conditions' => [],
            'active_nodes' => [],
            'active_edges' => [],
            'applied_migrations' => ['1.0.0-mig.001', '1.0.0-mig.012'],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertSnapshotMatches(array $expected, array $actual): void
    {
        self::assertSame($expected['nodes'], $actual['nodes']);
        self::assertSame($expected['edges'], $actual['edges']);
        self::assertSame($expected['labels'], $actual['labels']);
        self::assertSame($expected['metadata'], $actual['metadata']);
        self::assertSame($expected['conditions'], $actual['conditions']);
        self::assertSame($expected['outputs'], $actual['outputs']);
        self::assertSame($expected['disabled_edges'] ?? [], $actual['disabled_edges'] ?? []);
    }
}
