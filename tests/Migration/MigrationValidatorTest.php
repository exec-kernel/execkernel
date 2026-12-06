<?php

declare(strict_types=1);

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\StrictValidationException;
use ExecKernel\Infrastructure\Migration\MigrationValidator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class MigrationValidatorTest extends TestCase
{
    public function testValidMigrationPassesValidation(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.002',
            author: 'example.author',
            description: 'Añadir nodo FAQ',
            actions: [
                [
                    'type' => MigrationAction::ADD_NODE,
                    'nodeId' => 3,
                    'metadata' => [
                        'title' => ['es' => 'FAQ'],
                    ],
                    'is_terminal' => true,
                ],
                ['type' => MigrationAction::ADD_EDGE, 'edgeId' => 11, 'from' => 1, 'to' => 3],
            ],
        );

        $validator = new MigrationValidator();
        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testInvalidActionTypeThrowsException(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.003',
            author: null,
            description: null,
            actions: [
                ['type' => 'UNKNOWN_ACTION'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid action type');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider invalidVersionProvider
     */
    public function testInvalidVersionThrowsException(string $version): void
    {
        $plan = new MigrationPlan(
            version: $version,
            author: 'example.author',
            description: 'Versión inválida',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration version must follow the');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testEmptyActionsThrowsException(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.005',
            author: 'example.author',
            description: 'Plan sin acciones',
            actions: [],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration plan must include at least one action.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testStrictModeRejectsActiveNodeRemoval(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.004',
            author: 'example.author',
            description: 'Eliminar nodo activo',
            actions: [
                ['type' => MigrationAction::REMOVE_NODE, 'nodeId' => 1],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot remove an active node');

        $validator->validate($plan, $this->activeNodeSnapshot(), CompatibilityMode::STRICT);
    }

    public function testStrictModeRequiresActiveMetadata(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.020',
            author: 'example.author',
            description: 'Snapshot sin metadatos activos',
            actions: [
                [
                    'type' => MigrationAction::ADD_NODE,
                    'nodeId' => 3,
                    'metadata' => ['title' => ['es' => 'Nuevo']],
                ],
            ],
        );

        $snapshot = $this->baseSnapshot();
        unset($snapshot['active_nodes'], $snapshot['active_edges']);

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Strict snapshot requires active_nodes and active_edges.');

        $validator->validate($plan, $snapshot, CompatibilityMode::STRICT);
    }

    public function testAddNodeRequiresMetadata(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.006',
            author: 'example.author',
            description: 'Nodo sin metadata',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Action requires a valid metadata.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testLooseModeAllowsDuplicateAddNode(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.016',
            author: 'example.author',
            description: 'Nodo duplicado en modo idempotente',
            actions: [
                [
                    'type' => MigrationAction::ADD_NODE,
                    'nodeId' => 1,
                    'metadata' => [],
                ],
            ],
        );

        $validator = new MigrationValidator();
        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testLooseModeAllowsDuplicateAddEdge(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.017',
            author: 'example.author',
            description: 'Edge duplicado en modo idempotente',
            actions: [
                ['type' => MigrationAction::ADD_EDGE, 'edgeId' => 10, 'from' => 1, 'to' => 2],
            ],
        );

        $validator = new MigrationValidator();
        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testLooseModeAllowsDuplicateAddRule(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.018',
            author: 'example.author',
            description: 'Regla duplicada en modo idempotente',
            actions: [
                [
                    'type' => MigrationAction::ADD_RULE,
                    'edgeId' => 10,
                    'rule' => [
                        'rule' => 'context_value',
                        'params' => [
                            'key' => 'foo',
                            'operator' => '=',
                            'value' => 'bar',
                        ],
                    ],
                ],
            ],
        );

        $validator = new MigrationValidator();
        $validator->validate($plan, $this->snapshotWithCondition(), CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testUpdateEdgeLabelsRequiresLabelsArray(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.013',
            author: 'example.author',
            description: 'Labels inválidos',
            actions: [
                ['type' => MigrationAction::UPDATE_EDGE_LABELS, 'edgeId' => 10, 'labels' => 'invalid'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Action requires a valid labels.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testRenameNodeRequiresTitle(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.007',
            author: 'example.author',
            description: 'Rename sin title',
            actions: [
                ['type' => MigrationAction::RENAME_NODE, 'nodeId' => 1, 'lang' => 'es'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Action requires a valid title.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider invalidSetTitleProvider
     */
    public function testSetTitleRequiresLangAndValue(array $action, string $message): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.019',
            author: 'example.author',
            description: 'Set title inválido',
            actions: [$action],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testAddRuleRequiresPayload(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.008',
            author: 'example.author',
            description: 'Regla sin payload',
            actions: [
                ['type' => MigrationAction::ADD_RULE, 'edgeId' => 10],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Action requires a valid rule.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testAddTranslationRequiresMetadataFields(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.020',
            author: 'example.author',
            description: 'Traducción sin metadata',
            actions: [
                ['type' => MigrationAction::ADD_TRANSLATION, 'nodeId' => 1, 'lang' => 'es'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Translation must include at least one metadata field.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testStrictModeRejectsInvalidPostMigrationGraph(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.009',
            author: 'example.author',
            description: 'Edge sin label en modo estricto',
            actions: [
                ['type' => MigrationAction::ADD_EDGE, 'edgeId' => 11, 'from' => 1, 'to' => 2],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(StrictValidationException::class);

        $validator->validate($plan, $this->strictSnapshot(), CompatibilityMode::STRICT);
    }

    public function testRemoveNodeRemovesOutputsFromPostMigrationSnapshot(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.021',
            author: 'example.author',
            description: 'Eliminar nodo con outputs',
            actions: [
                ['type' => MigrationAction::REMOVE_EDGE, 'edgeId' => 10],
                ['type' => MigrationAction::REMOVE_NODE, 'nodeId' => 2],
            ],
        );

        $validator = new MigrationValidator();
        $validator->validate($plan, $this->snapshotWithOutputs(), CompatibilityMode::LOOSE);

        self::assertTrue(true);
    }

    public function testFlowVersionActionRequiresVersion(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.010',
            author: 'example.author',
            description: 'Versión requerida',
            actions: [
                ['type' => MigrationAction::CREATE_FLOW_VERSION],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Action requires a valid version.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testFlowVersionActionRejectsInvalidSemver(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.011',
            author: 'example.author',
            description: 'SemVer inválido',
            actions: [
                ['type' => MigrationAction::CREATE_FLOW_VERSION, 'value' => '1.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Flow version must follow SemVer.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testSetDefaultFlowVersionRequiresExistingVersion(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.012',
            author: 'example.author',
            description: 'Set default inexistente',
            actions: [
                ['type' => MigrationAction::SET_DEFAULT_FLOW_VERSION, 'value' => '2.0.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set as default a nonexistent version');

        $validator->validate($plan, $this->versionedSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testDeprecateFlowVersionRequiresExistingVersion(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.013',
            author: 'example.author',
            description: 'Deprecate inexistente',
            actions: [
                ['type' => MigrationAction::DEPRECATE_FLOW_VERSION, 'value' => '2.0.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot deprecate a nonexistent version');

        $validator->validate($plan, $this->versionedSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider missingVersionMetadataProvider
     */
    public function testSnapshotMissingVersionMetadataThrowsException(string $missingKey): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.014',
            author: 'example.author',
            description: 'Snapshot sin metadatos de versión',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        );

        $snapshot = $this->baseSnapshot();
        unset($snapshot[$missingKey]);

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Migration snapshot requires %s.', $missingKey));

        $validator->validate($plan, $snapshot, CompatibilityMode::LOOSE);
    }

    public function testSnapshotMissingGraphCodeThrowsException(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.015',
            author: 'example.author',
            description: 'Snapshot sin graph_code',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        );

        $snapshot = $this->baseSnapshot();
        unset($snapshot['graph_code']);

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Migration snapshot requires graph_code.');

        $validator->validate($plan, $snapshot, CompatibilityMode::LOOSE);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidVersionProvider(): array
    {
        return [
            'missing_mig_segment' => ['1.0.0'],
            'missing_patch' => ['1.0-mig.001'],
            'missing_migration_number' => ['1.0.0-mig'],
            'missing_patch_number' => ['1.0.0-mig.'],
            'suffix_text' => ['1.0.0-mig.abc'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function missingVersionMetadataProvider(): array
    {
        return [
            'missing_engine_version' => ['engine_version'],
            'missing_graph_version' => ['graph_version'],
            'missing_dsl_version' => ['dsl_version'],
            'missing_schema_version' => ['schema_version'],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidSetTitleProvider(): array
    {
        return [
            'missing_lang' => [
                ['type' => MigrationAction::SET_TITLE, 'nodeId' => 1, 'value' => 'Inicio'],
                'Action requires a valid lang.',
            ],
            'missing_value' => [
                ['type' => MigrationAction::SET_TITLE, 'nodeId' => 1, 'lang' => 'es'],
                'Action requires a valid value.',
            ],
        ];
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
            'active_nodes' => [],
            'active_edges' => [],
            'applied_migrations' => ['1.0.0-mig.001'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function activeNodeSnapshot(): array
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
            ],
            'edges' => [],
            'active_nodes' => [1],
            'active_edges' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function strictSnapshot(): array
    {
        return [
            'graph_code' => 'demo_flow',
            'engine_version' => '1.0.0',
            'graph_version' => '1.0.0',
            'dsl_version' => '1.0',
            'schema_version' => '1.0',
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'content', 'label' => 'Final', 'content' => 'Salida'],
            ],
            'conditions' => [],
            'active_nodes' => [],
            'active_edges' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function versionedSnapshot(): array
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
            'flow_versions' => ['1.0.0', '1.1.0'],
            'default_flow_version' => '1.1.0',
            'active_nodes' => [],
            'active_edges' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotWithOutputs(): array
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
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 1, 'to' => 3],
            ],
            'outputs' => [
                [
                    'node_id' => 2,
                    'type' => 'content',
                    'label' => 'Fin',
                    'content' => 'Salida',
                ],
            ],
            'active_nodes' => [],
            'active_edges' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotWithCondition(): array
    {
        $snapshot = $this->baseSnapshot();
        $snapshot['conditions'] = [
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

        return $snapshot;
    }
}
