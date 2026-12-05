<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Infrastructure\Migration\MigrationCliAdapter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class MigrationCliAdapterTest extends TestCase
{
    public function testInspectReadsMigrationPlan(): void
    {
        $planPath = $this->writeTempFile(json_encode([
            'version' => '1.0.0-mig.100',
            'author' => 'cli.adapter',
            'description' => 'Plan de prueba',
            'actions' => [
                ['type' => 'ADD_NODE', 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        ], JSON_THROW_ON_ERROR));

        $adapter = new MigrationCliAdapter();
        $summary = $adapter->inspect($planPath);

        self::assertSame('1.0.0-mig.100', $summary['version']);
        self::assertSame('cli.adapter', $summary['author']);
        self::assertSame('Plan de prueba', $summary['description']);
        self::assertSame(1, $summary['actions_count']);
    }

    public function testApplyAndRollbackWorkWithSnapshots(): void
    {
        $planPath = $this->writeTempFile(json_encode([
            'version' => '1.0.0-mig.101',
            'author' => 'cli.adapter',
            'description' => 'Agregar nodo',
            'actions' => [
                ['type' => 'ADD_NODE', 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']], 'is_terminal' => true],
                ['type' => 'ADD_EDGE', 'edgeId' => 11, 'from' => 1, 'to' => 3],
            ],
        ], JSON_THROW_ON_ERROR));

        $graphBefore = $this->baseSnapshot();
        $graphBeforePath = $this->writeTempFile(json_encode($graphBefore, JSON_THROW_ON_ERROR));
        $adapter = new MigrationCliAdapter();
        $updatedSnapshot = $adapter->apply($planPath, $graphBeforePath, CompatibilityMode::LOOSE);

        self::assertCount(3, $updatedSnapshot['nodes']);
        self::assertContains('1.0.0-mig.101', $updatedSnapshot['applied_migrations']);
        $graphAfterPath = $this->writeTempFile(json_encode($updatedSnapshot, JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));

        $result = $adapter->rollback(
            planPath: $planPath,
            graphBeforePath: $graphBeforePath,
            graphAfterPath: $graphAfterPath,
            rollbackVersion: '1.0.0-mig.102',
            mode: CompatibilityMode::LOOSE,
        );

        self::assertSame('1.0.0-mig.102', $result['rollback_plan']['version']);
        self::assertCount(2, $result['graph_snapshot']['nodes']);
    }

    public function testDiffDetectsMetadataLabelsAndRulePatch(): void
    {
        $graphBefore = $this->baseSnapshot();
        $graphBefore['labels'] = [
            ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
        ];
        $graphBefore['conditions'] = [
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'foo',
                    'operator' => '=',
                    'value' => 'bar',
                ],
            ],
        ];

        $graphAfter = $graphBefore;
        $graphAfter['metadata'][0]['title'] = 'Inicio actualizado';
        $graphAfter['labels'] = [
            ['edge_id' => 10, 'lang' => 'es', 'text' => 'Seguir'],
            ['edge_id' => 10, 'lang' => 'en', 'text' => 'Continue'],
        ];
        $graphAfter['conditions'] = [
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'foo',
                    'operator' => '=',
                    'value' => 'baz',
                ],
            ],
        ];

        $beforePath = $this->writeTempFile(json_encode($graphBefore, JSON_THROW_ON_ERROR));
        $afterPath = $this->writeTempFile(json_encode($graphAfter, JSON_THROW_ON_ERROR));

        $adapter = new MigrationCliAdapter();
        $plan = $adapter->diff($beforePath, $afterPath, '1.0.0-mig.200');

        self::assertSame([
            [
                'type' => MigrationAction::SET_TITLE,
                'nodeId' => 1,
                'lang' => 'es',
                'value' => 'Inicio actualizado',
            ],
            [
                'type' => MigrationAction::UPDATE_EDGE_LABELS,
                'edgeId' => 10,
                'labels' => [
                    'es' => 'Seguir',
                    'en' => 'Continue',
                ],
            ],
            [
                'type' => MigrationAction::PATCH_RULE,
                'edgeId' => 10,
                'rule' => [
                    'rule' => 'context_value',
                    'params' => [
                        'key' => 'foo',
                        'operator' => '=',
                        'value' => 'baz',
                    ],
                ],
            ],
        ], $plan->actions);
    }

    public function testDiffUsesFullUpdatesForMetadataRemovalsAndRuleChanges(): void
    {
        $graphBefore = $this->baseSnapshot();
        foreach ($graphBefore['metadata'] as $index => $entry) {
            if (($entry['node_id'] ?? null) === 2 && ($entry['lang'] ?? null) === 'es') {
                $graphBefore['metadata'][$index]['subtitle'] = 'Detalle';
            }
        }
        $graphBefore['conditions'] = [
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'foo',
                    'operator' => '=',
                    'value' => 'bar',
                ],
            ],
        ];

        $graphAfter = $graphBefore;
        foreach ($graphAfter['metadata'] as $index => $entry) {
            if (($entry['node_id'] ?? null) === 2 && ($entry['lang'] ?? null) === 'es') {
                unset($graphAfter['metadata'][$index]['subtitle']);
            }
        }
        $graphAfter['conditions'] = [
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'foo',
                    'operator' => '=',
                    'value' => 'bar',
                ],
            ],
            [
                'edge_id' => 10,
                'rule' => 'visited_node',
                'params' => [
                    'node_id' => 2,
                    'must_be_visited' => true,
                ],
            ],
        ];

        $beforePath = $this->writeTempFile(json_encode($graphBefore, JSON_THROW_ON_ERROR));
        $afterPath = $this->writeTempFile(json_encode($graphAfter, JSON_THROW_ON_ERROR));

        $adapter = new MigrationCliAdapter();
        $plan = $adapter->diff($beforePath, $afterPath, '1.0.0-mig.201');

        self::assertSame([
            [
                'type' => MigrationAction::UPDATE_NODE_METADATA,
                'nodeId' => 2,
                'metadata' => [
                    'title' => [
                        'es' => 'Paso',
                    ],
                ],
            ],
            [
                'type' => MigrationAction::UPDATE_EDGE_RULES,
                'edgeId' => 10,
                'rules' => [
                    [
                        'rule' => 'context_value',
                        'params' => [
                            'key' => 'foo',
                            'operator' => '=',
                            'value' => 'bar',
                        ],
                    ],
                    [
                        'rule' => 'visited_node',
                        'params' => [
                            'node_id' => 2,
                            'must_be_visited' => true,
                        ],
                    ],
                ],
            ],
        ], $plan->actions);
    }

    private function writeTempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'execkernel_mig_');
        if ($path === false) {
            throw new RuntimeException('No se pudo crear archivo temporal.');
        }

        $written = file_put_contents($path, $contents);
        if ($written === false) {
            throw new RuntimeException('No se pudo escribir archivo temporal.');
        }

        return $path;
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
            'metadata' => [
                ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['node_id' => 2, 'lang' => 'es', 'title' => 'Paso'],
            ],
            'outputs' => [],
            'conditions' => [],
            'active_nodes' => [],
            'active_edges' => [],
            'applied_migrations' => [],
        ];
    }
}
