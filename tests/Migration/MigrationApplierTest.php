<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class MigrationApplierTest extends TestCase
{
    public function testApplyAddsNodesAndEdges(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.020',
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
                    'labels' => [
                        'es' => 'Ir a FAQ',
                    ],
                ],
            ],
        );

        $applier = new MigrationApplier();
        $snapshot = $applier->apply($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);

        self::assertCount(3, $snapshot['nodes']);
        self::assertCount(2, $snapshot['edges']);
        self::assertSame('1.0.0-mig.020', $snapshot['applied_migrations'][1]);

        $labels = $snapshot['labels'] ?? [];
        self::assertCount(1, $labels);
        self::assertSame(11, $labels[0]['edge_id']);
        self::assertSame('es', $labels[0]['lang']);
    }

    public function testApplyRenamesNodeTitle(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.021',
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
        $snapshot = $applier->apply($plan, $this->snapshotWithMetadata(), CompatibilityMode::LOOSE);

        self::assertSame('Inicio actualizado', $snapshot['metadata'][0]['title']);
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
}
