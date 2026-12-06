<?php

declare(strict_types=1);

use ExecKernel\Exception\DuplicateNodeIdException;
use ExecKernel\Exception\DuplicateLabelException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\MissingRootException;
use ExecKernel\Exception\NonTerminalOutputException;
use ExecKernel\Exception\StrictValidationException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Exception\UnknownRuleTypeException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Validation\Rules\ConditionTypeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\ConditionValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\EdgeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\LabelValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\MetadataValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\NodeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\OutputValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\ReferenceValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\SemanticValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\StructuralValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\VersionCompatibilityRule;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class ValidationTest extends TestCase
{
    public function testPipelineAcceptsValidGraph(): void
    {
        $data = $this->createValidData();

        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
        )->validate($data);

        self::assertTrue(true);
    }

    public function testStructuralRuleDetectsMissingRoot(): void
    {
        $rule = new StructuralValidationRule();
        $data = $this->createValidData(nodes: []);

        try {
            $rule->validate($data);
            self::fail('Expected MissingRootException');
        } catch (MissingRootException $exception) {
            self::assertSame('EK-GRAPH-001', $exception->ekCode);
        }
    }

    public function testStructuralRuleDetectsDuplicateNodeIds(): void
    {
        $rule = new StructuralValidationRule();
        $nodes = [
            ['id' => 1, 'is_terminal' => false],
            ['id' => 1, 'is_terminal' => true],
        ];
        $data = $this->createValidData(nodes: $nodes);

        $this->expectException(DuplicateNodeIdException::class);

        $rule->validate($data);
    }

    public function testMetadataRuleDetectsUnknownLanguage(): void
    {
        $rule = new MetadataValidationRule();
        $metadata = [
            ['id' => 1, 'node_id' => 1, 'lang' => 'fr', 'title' => 'Inicio'],
        ];
        $data = $this->createValidData(metadata: $metadata, allowedLangs: ['es', 'en']);

        $this->expectException(UnknownLanguageException::class);

        $rule->validate($data);
    }

    public function testLabelRuleDetectsDuplicate(): void
    {
        $rule = new LabelValidationRule();
        $labels = [
            ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ['edge_id' => 10, 'lang' => 'es', 'text' => 'Seguir'],
        ];
        $data = $this->createValidData(labels: $labels);

        $this->expectException(DuplicateLabelException::class);

        $rule->validate($data);
    }

    public function testStrictMetadataRequiresDefaultLang(): void
    {
        $rule = new MetadataValidationRule(true);
        $metadata = [
            ['id' => 1, 'node_id' => 1, 'lang' => 'en', 'title' => 'Start'],
            ['id' => 2, 'node_id' => 2, 'lang' => 'en', 'title' => 'End'],
        ];
        $data = $this->createValidData(metadata: $metadata, allowedLangs: ['es', 'en']);

        $this->expectException(StrictValidationException::class);

        $rule->validate($data);
    }

    public function testStrictLabelsRequireDefaultLang(): void
    {
        $rule = new LabelValidationRule(true);
        $labels = [
            ['edge_id' => 10, 'lang' => 'en', 'text' => 'Continue'],
        ];
        $data = $this->createValidData(labels: $labels, allowedLangs: ['es', 'en']);

        $this->expectException(StrictValidationException::class);

        $rule->validate($data);
    }

    public function testOutputRuleRejectsNonTerminal(): void
    {
        $rule = new OutputValidationRule();
        $outputs = [
            [
                'node_id' => 1,
                'type' => 'content',
                'url' => 'https://example.com',
                'label' => 'Finalizar',
                'content' => 'Texto',
            ],
        ];
        $data = $this->createValidData(outputs: $outputs);

        $this->expectException(NonTerminalOutputException::class);

        $rule->validate($data);
    }

    public function testReferenceRuleDetectsBrokenEdge(): void
    {
        $rule = new ReferenceValidationRule();
        $edges = [
            ['id' => 10, 'from' => 1, 'to' => 99],
        ];
        $data = $this->createValidData(edges: $edges);

        try {
            $rule->validate($data);
            self::fail('Expected reference validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-010', $exception->ekCode);
        }
    }

    public function testNodeRuleDetectsTerminalRoot(): void
    {
        $rule = new NodeValidationRule();
        $nodes = [
            ['id' => 1, 'is_terminal' => true],
            ['id' => 2, 'is_terminal' => true],
        ];
        $data = $this->createValidData(nodes: $nodes);

        try {
            $rule->validate($data);
            self::fail('Expected node validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-020', $exception->ekCode);
        }
    }

    public function testEdgeRuleDetectsSelfLoop(): void
    {
        $rule = new EdgeValidationRule();
        $edges = [
            ['id' => 10, 'from' => 1, 'to' => 1],
        ];
        $data = $this->createValidData(edges: $edges);

        try {
            $rule->validate($data);
            self::fail('Expected edge validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-031', $exception->ekCode);
        }
    }

    public function testConditionRuleDetectsUnknownType(): void
    {
        $rule = new ConditionValidationRule();
        $conditions = [
            ['edge_id' => 10, 'rule' => '', 'params' => []],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            $rule->validate($data);
            self::fail('Expected condition validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-040', $exception->ekCode);
        }
    }

    public function testConditionTypeRuleRejectsUnknownRule(): void
    {
        $rule = new ConditionTypeValidationRule();
        $conditions = [
            ['edge_id' => 10, 'rule' => 'unknown', 'params' => []],
        ];
        $data = $this->createValidData(conditions: $conditions);

        $this->expectException(UnknownRuleTypeException::class);

        $rule->validate($data);
    }

    public function testDeadEdgeRuleDetectsContextExistenceConflict(): void
    {
        $conditions = [
            ['edge_id' => 10, 'rule' => 'context_value', 'params' => ['key' => 'flag', 'operator' => 'exists']],
            ['edge_id' => 10, 'rule' => 'context_value', 'params' => ['key' => 'flag', 'operator' => 'not_exists']],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
            )->validate($data);
            self::fail('Expected impossible edge validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-040', $exception->ekCode);
        }
    }

    public function testDeadEdgeRuleDetectsContextEqualityConflict(): void
    {
        $conditions = [
            ['edge_id' => 10, 'rule' => 'context_value', 'params' => ['key' => 'status', 'operator' => '==', 'value' => 'active']],
            ['edge_id' => 10, 'rule' => 'context_value', 'params' => ['key' => 'status', 'operator' => '!=', 'value' => 'active']],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
            )->validate($data);
            self::fail('Expected impossible edge validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-040', $exception->ekCode);
        }
    }

    public function testDeadEdgeRuleDetectsTemporalRangeConflict(): void
    {
        $conditions = [
            [
                'edge_id' => 10,
                'rule' => 'date_range',
                'params' => ['start_date' => '2025-01-01', 'end_date' => '2025-01-31'],
            ],
            [
                'edge_id' => 10,
                'rule' => 'date_range',
                'params' => ['start_date' => '2025-02-01', 'end_date' => '2025-02-28'],
            ],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
            )->validate($data);
            self::fail('Expected impossible edge validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-040', $exception->ekCode);
        }
    }

    public function testCustomRuleRequiresAllowlistInStrictMode(): void
    {
        $conditions = [
            ['edge_id' => 10, 'rule' => 'custom_rule', 'params' => ['handler' => 'allowed_handler']],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
                strict: true,
            )->validate($data);
            self::fail('Expected custom_rule allowlist requirement failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-041', $exception->ekCode);
        }
    }

    public function testCustomRuleAllowlistAcceptsKnownHandler(): void
    {
        $conditions = [
            ['edge_id' => 10, 'rule' => 'custom_rule', 'params' => ['handler' => 'allowed_handler']],
        ];
        $data = $this->createValidData(conditions: $conditions);

        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
            strict: true,
            allowedCustomHandlers: ['allowed_handler'],
        )->validate($data);

        self::assertTrue(true);
    }

    public function testCustomRuleAllowlistRejectsUnknownHandler(): void
    {
        $conditions = [
            ['edge_id' => 10, 'rule' => 'custom_rule', 'params' => ['handler' => 'not_allowed']],
        ];
        $data = $this->createValidData(conditions: $conditions);

        try {
            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
                strict: true,
                allowedCustomHandlers: ['allowed_handler'],
            )->validate($data);
            self::fail('Expected custom_rule allowlist failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-041', $exception->ekCode);
        }
    }

    public function testSemanticRuleDetectsUnreachableNode(): void
    {
        $rule = new SemanticValidationRule();
        $nodes = [
            ['id' => 1, 'is_terminal' => false],
            ['id' => 2, 'is_terminal' => true],
            ['id' => 3, 'is_terminal' => true],
        ];
        $data = $this->createValidData(nodes: $nodes);

        try {
            $rule->validate($data);
            self::fail('Expected semantic validation failure');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-050', $exception->ekCode);
        }
    }

    public function testFlexibleModeAllowsMissingLabelsMetadataAndOutputs(): void
    {
        $nodes = [
            ['id' => 1, 'is_terminal' => false],
            ['id' => 2, 'is_terminal' => true],
        ];
        $edges = [
            ['id' => 10, 'from' => 1, 'to' => 2],
        ];
        $data = $this->createValidData(
            nodes: $nodes,
            edges: $edges,
            labels: [],
            metadata: [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
            ],
            outputs: [],
            conditions: [],
        );

        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
            strict: false,
        )->validate($data);

        self::assertTrue(true);
    }

    public function testVersionRuleDetectsIncompatibility(): void
    {
        $rule = new VersionCompatibilityRule('2.0.0', CompatibilityMode::LOOSE);
        $data = $this->createValidData(graphVersion: '1.0.0', dslVersion: '3.4');

        $this->expectException(VersionCompatibilityException::class);

        $rule->validate($data);
    }

    public function testLooseModeAllowsNonSemverGraphVersionWithWarning(): void
    {
        $data = $this->createValidData(graphVersion: '2025.04-demo2');

        $result = GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
        )->validate($data);

        self::assertTrue($result->hasWarnings());
        self::assertSame(
            'Graph version is not SemVer. Compatibility was not verified.',
            $result->warnings()[0]->message,
        );
    }

    public function testSchemaImporterRejectsIncompatibleVersions(): void
    {
        $schema = $this->baseSchemaPayload(graphVersion: '2.0.0', dslVersion: '1.0');
        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $importer->importJson($schema);
    }

    public function testSchemaImporterStrictModeRejectsDslWarnings(): void
    {
        $schema = $this->baseSchemaPayload(graphVersion: '1.0.0', dslVersion: '2.1', schemaVersion: '1.0');
        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::STRICT);

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('DSL version is incompatible with strict mode.');

        $importer->importJson($schema);
    }

    public function testSchemaImporterStrictModeRequiresVersions(): void
    {
        $schema = [
            'graph' => [
                'startNode' => 1,
                'code' => 'graph-code',
                'defaultLang' => 'es',
                'allowedLangs' => ['es'],
            ],
            'nodes' => [
                [
                    'id' => 1,
                    'type' => 'decision',
                    'metadata' => [
                        'title' => ['es' => 'Inicio'],
                    ],
                ],
                [
                    'id' => 2,
                    'type' => 'terminal',
                    'metadata' => [
                        'title' => ['es' => 'Fin'],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 10,
                    'from' => 1,
                    'to' => 2,
                    'labels' => [
                        ['lang' => 'es', 'text' => 'Continuar'],
                    ],
                    'rules' => [],
                ],
            ],
            'terminals' => [
                [
                    'nodeId' => 2,
                    'type' => 'content',
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
        ];

        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::STRICT);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is required in strict mode.');

        $importer->importJson($schema);
    }

    public function testSchemaImporterRejectsIncompatibleSchemaVersion(): void
    {
        $schema = $this->baseSchemaPayload(graphVersion: '1.0.0', dslVersion: '1.0', schemaVersion: '3.0');
        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Schema version is incompatible with the engine.');

        $importer->importJson($schema);
    }

    public function testArrayGraphLoaderRejectsIncompatibleVersions(): void
    {
        $payload = $this->baseArrayPayload(graphVersion: '2.0.0', dslVersion: '1.0', schemaVersion: '1.0');
        $loader = new ArrayGraphLoader($payload, engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $loader->load(1);
    }

    public function testArrayGraphLoaderStrictModeRejectsDslWarnings(): void
    {
        $payload = $this->baseArrayPayload(graphVersion: '1.0.0', dslVersion: '2.1', schemaVersion: '1.0');
        $loader = new ArrayGraphLoader($payload, engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::STRICT);

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('DSL version is incompatible with strict mode.');

        $loader->load(1);
    }

    public function testMermaidImporterRejectsIncompatibleVersions(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: demo_flow
  %% lang: es
  %% graph_version: 2.0.0
  %% dsl_version: 3.0
  %% root: A
  A[Inicio]
  A --> B
  B((Fin))
MERMAID;

        $importer = new MermaidImporter(engineVersion: '1.0.0');

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $importer->import($diagram);
    }

    public function testMermaidImporterRejectsIncompatibleSchemaVersion(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: demo_flow
  %% lang: es
  %% root: A
  A[Inicio]
  A --> B
  B((Fin))
MERMAID;

        $importer = new MermaidImporter(engineVersion: '1.0.0', schemaVersion: '3.0');

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Schema version is incompatible with the engine.');

        $importer->import($diagram);
    }

    public function testMermaidImporterStrictModeRequiresVersions(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: demo_flow
  %% lang: es
  %% root: A
  A[Inicio]
  A --> B
  B((Fin))
MERMAID;

        $importer = new MermaidImporter(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::STRICT,
            schemaVersion: '1.0',
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is required in strict mode.');

        $importer->import($diagram);
    }

    private function createValidData(
        array $nodes = null,
        array $edges = null,
        array $labels = null,
        array $metadata = null,
        array $outputs = null,
        array $conditions = null,
        ?string $graphVersion = '1.0.0',
        ?string $dslVersion = '1.0',
        array $allowedLangs = ['es'],
        ?string $schemaVersion = null,
    ): RawGraphData {
        return new RawGraphData(
            rootNodeId: 1,
            graphCode: 'graph-code',
            nodes: $nodes ?? [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            edges: $edges ?? [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            labels: $labels ?? [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            metadata: $metadata ?? [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            outputs: $outputs ?? [
                [
                    'node_id' => 2,
                    'type' => 'content',
                    'url' => 'https://example.com',
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
            conditions: $conditions ?? [
                ['edge_id' => 10, 'rule' => 'visited_node', 'params' => ['nodeId' => 1]],
            ],
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            defaultLang: 'es',
            allowedLangs: $allowedLangs,
            schemaVersion: $schemaVersion,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSchemaPayload(string $graphVersion, string $dslVersion, ?string $schemaVersion = null): array
    {
        $payload = [
            'graph' => [
                'startNode' => 1,
                'code' => 'graph-code',
                'version' => $graphVersion,
                'defaultLang' => 'es',
                'allowedLangs' => ['es'],
            ],
            'nodes' => [
                [
                    'id' => 1,
                    'type' => 'decision',
                    'metadata' => [
                        'title' => ['es' => 'Inicio'],
                    ],
                ],
                [
                    'id' => 2,
                    'type' => 'terminal',
                    'metadata' => [
                        'title' => ['es' => 'Fin'],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 10,
                    'from' => 1,
                    'to' => 2,
                    'labels' => [
                        ['lang' => 'es', 'text' => 'Continuar'],
                    ],
                    'rules' => [],
                ],
            ],
            'terminals' => [
                [
                    'nodeId' => 2,
                    'type' => 'content',
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
            'dsl_version' => $dslVersion,
        ];

        if ($schemaVersion !== null) {
            $payload['schema_version'] = $schemaVersion;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseArrayPayload(string $graphVersion, string $dslVersion, ?string $schemaVersion = null): array
    {
        $payload = [
            'graph_id' => 1,
            'graph_code' => 'graph-code',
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
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                [
                    'node_id' => 2,
                    'type' => 'content',
                    'url' => null,
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
            'conditions' => [
                ['edge_id' => 10, 'rule' => 'visited_node', 'params' => ['nodeId' => 1]],
            ],
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        if ($schemaVersion !== null) {
            $payload['schema_version'] = $schemaVersion;
        }

        return $payload;
    }
}
