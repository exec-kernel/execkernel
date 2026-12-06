<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\RollbackPlanBuilder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class RollbackPlanBuilderTest extends TestCase
{
    public function testRollbackRestoresSnapshot(): void
    {
        $original = $this->baseSnapshot();

        $plan = new MigrationPlan(
            version: '1.0.0-mig.030',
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
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.031');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
    }

    public function testRollbackRestoresRenamedNodeTitle(): void
    {
        $original = $this->snapshotWithMetadata();

        $plan = new MigrationPlan(
            version: '1.0.0-mig.040',
            author: 'example.author',
            description: 'Renombrar nodo',
            actions: [
                [
                    'type' => MigrationAction::RENAME_NODE,
                    'nodeId' => 1,
                    'lang' => 'es',
                    'title' => 'Inicio actualizado',
                ],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.041');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
    }

    public function testRollbackRestoresTerminalFlag(): void
    {
        $original = $this->baseSnapshot();
        $original['nodes'][1]['is_terminal'] = false;
        $original['nodes'][] = ['id' => 3, 'is_terminal' => true];
        $original['edges'][] = ['id' => 11, 'from' => 1, 'to' => 3];
        $original['edges'][] = ['id' => 12, 'from' => 2, 'to' => 3];

        $plan = new MigrationPlan(
            version: '1.0.0-mig.050',
            author: 'example.author',
            description: 'Marcar terminal',
            actions: [
                [
                    'type' => MigrationAction::MARK_AS_TERMINAL,
                    'nodeId' => 2,
                ],
                ['type' => MigrationAction::REMOVE_EDGE, 'edgeId' => 12],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.051');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
    }

    public function testRollbackRestoresDisabledEdge(): void
    {
        $original = $this->baseSnapshot();

        $plan = new MigrationPlan(
            version: '1.0.0-mig.060',
            author: 'example.author',
            description: 'Desactivar edge',
            actions: [
                [
                    'type' => MigrationAction::DISABLE_EDGE,
                    'edgeId' => 10,
                ],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.061');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
    }

    public function testRollbackRestoresEnabledEdgeWhenPreviouslyDisabled(): void
    {
        $original = $this->baseSnapshot();
        $original['disabled_edges'] = [10];

        $plan = new MigrationPlan(
            version: '1.0.0-mig.070',
            author: 'example.author',
            description: 'Activar edge',
            actions: [
                [
                    'type' => MigrationAction::ENABLE_EDGE,
                    'edgeId' => 10,
                ],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.071');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
    }

    public function testRollbackRestoresSetNodeTerminalFlag(): void
    {
        $original = $this->baseSnapshot();
        $original['nodes'] = [
            ['id' => 1, 'is_terminal' => false],
            ['id' => 2, 'is_terminal' => true],
            ['id' => 3, 'is_terminal' => true],
        ];
        $original['edges'][] = ['id' => 11, 'from' => 1, 'to' => 3];

        $plan = new MigrationPlan(
            version: '1.0.0-mig.080',
            author: 'example.author',
            description: 'Actualizar terminal',
            actions: [
                [
                    'type' => MigrationAction::SET_NODE_TERMINAL,
                    'nodeId' => 2,
                    'is_terminal' => false,
                ],
                ['type' => MigrationAction::ADD_EDGE, 'edgeId' => 12, 'from' => 2, 'to' => 3],
            ],
        );

        $applier = new MigrationApplier();
        $applied = $applier->apply($plan, $original, CompatibilityMode::LOOSE);

        $builder = new RollbackPlanBuilder();
        $rollbackPlan = $builder->build($plan, $original, '1.0.0-mig.081');

        $rolledBack = $applier->apply($rollbackPlan, $applied, CompatibilityMode::LOOSE);

        $this->assertSnapshotMatches($original, $rolledBack);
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
            'applied_migrations' => ['1.0.0-mig.001'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotWithMetadata(): array
    {
        $snapshot = $this->baseSnapshot();
        $snapshot['metadata'] = [
            ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
        ];

        return $snapshot;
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
