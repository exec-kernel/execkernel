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
            author: 'raul.piera',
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
        $this->expectExceptionMessage('Tipo de acción inválido');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider invalidVersionProvider
     */
    public function testInvalidVersionThrowsException(string $version): void
    {
        $plan = new MigrationPlan(
            version: $version,
            author: 'raul.piera',
            description: 'Versión inválida',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La versión de migración debe seguir el formato');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testEmptyActionsThrowsException(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.005',
            author: 'raul.piera',
            description: 'Plan sin acciones',
            actions: [],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('El plan de migración debe incluir al menos una acción.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testStrictModeRejectsActiveNodeRemoval(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.004',
            author: 'raul.piera',
            description: 'Eliminar nodo activo',
            actions: [
                ['type' => MigrationAction::REMOVE_NODE, 'nodeId' => 1],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No se puede eliminar un nodo activo');

        $validator->validate($plan, $this->activeNodeSnapshot(), CompatibilityMode::STRICT);
    }

    public function testStrictModeRequiresActiveMetadata(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.020',
            author: 'raul.piera',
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
        $this->expectExceptionMessage('El snapshot estricto requiere active_nodes y active_edges.');

        $validator->validate($plan, $snapshot, CompatibilityMode::STRICT);
    }

    public function testAddNodeRequiresMetadata(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.006',
            author: 'raul.piera',
            description: 'Nodo sin metadata',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La acción requiere metadata válido.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testLooseModeAllowsDuplicateAddNode(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.016',
            author: 'raul.piera',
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
            author: 'raul.piera',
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
            author: 'raul.piera',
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
            author: 'raul.piera',
            description: 'Labels inválidos',
            actions: [
                ['type' => MigrationAction::UPDATE_EDGE_LABELS, 'edgeId' => 10, 'labels' => 'invalid'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La acción requiere labels válido.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testRenameNodeRequiresTitle(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.007',
            author: 'raul.piera',
            description: 'Rename sin title',
            actions: [
                ['type' => MigrationAction::RENAME_NODE, 'nodeId' => 1, 'lang' => 'es'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La acción requiere title válido.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider invalidSetTitleProvider
     */
    public function testSetTitleRequiresLangAndValue(array $action, string $message): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.019',
            author: 'raul.piera',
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
            author: 'raul.piera',
            description: 'Regla sin payload',
            actions: [
                ['type' => MigrationAction::ADD_RULE, 'edgeId' => 10],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La acción requiere rule válido.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testAddTranslationRequiresMetadataFields(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.020',
            author: 'raul.piera',
            description: 'Traducción sin metadata',
            actions: [
                ['type' => MigrationAction::ADD_TRANSLATION, 'nodeId' => 1, 'lang' => 'es'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La traducción debe incluir al menos un campo de metadata.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testStrictModeRejectsInvalidPostMigrationGraph(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.009',
            author: 'raul.piera',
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
            author: 'raul.piera',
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
            author: 'raul.piera',
            description: 'Versión requerida',
            actions: [
                ['type' => MigrationAction::CREATE_FLOW_VERSION],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La acción requiere versión válida.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testFlowVersionActionRejectsInvalidSemver(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.011',
            author: 'raul.piera',
            description: 'SemVer inválido',
            actions: [
                ['type' => MigrationAction::CREATE_FLOW_VERSION, 'value' => '1.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La versión del flujo debe seguir formato SemVer.');

        $validator->validate($plan, $this->baseSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testSetDefaultFlowVersionRequiresExistingVersion(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.012',
            author: 'raul.piera',
            description: 'Set default inexistente',
            actions: [
                ['type' => MigrationAction::SET_DEFAULT_FLOW_VERSION, 'value' => '2.0.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No se puede definir por defecto una versión inexistente');

        $validator->validate($plan, $this->versionedSnapshot(), CompatibilityMode::LOOSE);
    }

    public function testDeprecateFlowVersionRequiresExistingVersion(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.013',
            author: 'raul.piera',
            description: 'Deprecate inexistente',
            actions: [
                ['type' => MigrationAction::DEPRECATE_FLOW_VERSION, 'value' => '2.0.0'],
            ],
        );

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No se puede deprecar una versión inexistente');

        $validator->validate($plan, $this->versionedSnapshot(), CompatibilityMode::LOOSE);
    }

    /**
     * @dataProvider missingVersionMetadataProvider
     */
    public function testSnapshotMissingVersionMetadataThrowsException(string $missingKey): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.014',
            author: 'raul.piera',
            description: 'Snapshot sin metadatos de versión',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        );

        $snapshot = $this->baseSnapshot();
        unset($snapshot[$missingKey]);

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('El snapshot de migración requiere %s.', $missingKey));

        $validator->validate($plan, $snapshot, CompatibilityMode::LOOSE);
    }

    public function testSnapshotMissingGraphCodeThrowsException(): void
    {
        $plan = new MigrationPlan(
            version: '1.0.0-mig.015',
            author: 'raul.piera',
            description: 'Snapshot sin graph_code',
            actions: [
                ['type' => MigrationAction::ADD_NODE, 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        );

        $snapshot = $this->baseSnapshot();
        unset($snapshot['graph_code']);

        $validator = new MigrationValidator();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('El snapshot de migración requiere graph_code.');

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
                'La acción requiere lang válido.',
            ],
            'missing_value' => [
                ['type' => MigrationAction::SET_TITLE, 'nodeId' => 1, 'lang' => 'es'],
                'La acción requiere value válido.',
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
