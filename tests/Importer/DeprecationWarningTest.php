<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class DeprecationWarningTest extends TestCase
{
    public function testSchemaImporterWarnsOnDeprecatedField(): void
    {
        $schema = $this->baseSchemaPayload([
            'status' => 'deprecated',
        ]);
        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $importer->importJson($schema);

        $warning = $this->findWarningByContextValue($importer->warnings(), 'field', 'graph.status');

        self::assertNotNull($warning);
        self::assertSame('EK-WARN-033', $warning['ek_code'] ?? null);
        self::assertArrayHasKey('context', $warning);
        self::assertSame('graph.status', $warning['context']['field'] ?? null);
    }

    public function testSchemaImporterWarnsOnDeprecatedDslVersion(): void
    {
        $schema = $this->baseSchemaPayload();
        $schema['dsl_version'] = '2.1';

        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $importer->importJson($schema);

        $warning = $this->findWarningByContextValue($importer->warnings(), 'dsl_version', '2.1');

        self::assertNotNull($warning);
        self::assertSame('EK-WARN-033', $warning['ek_code'] ?? null);
        self::assertSame('1.0.0', $warning['context']['engine_version'] ?? null);
    }

    public function testSchemaImporterWarnsOnSchemaVersionCompatibility(): void
    {
        $schema = $this->baseSchemaPayload();
        $schema['schema_version'] = '2.1';

        $importer = new SchemaImporter(engineVersion: '1.0.0', compatibilityMode: CompatibilityMode::LOOSE);

        $importer->importJson($schema);

        $warning = $this->findWarningByContextValue($importer->warnings(), 'schema_version', '2.1');

        self::assertNotNull($warning);
        self::assertSame('EK-WARN-033', $warning['ek_code'] ?? null);
        self::assertSame('1.0.0', $warning['context']['engine_version'] ?? null);
    }

    public function testMermaidImporterWarnsOnDeprecatedDslVersion(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: demo_flow
  %% lang: es
  %% root: A
  %% dsl_version: 2.1
  A[Inicio]
  B((Fin))
  A --> B
MERMAID;

        $importer = new MermaidImporter(engineVersion: '1.0.0');
        $result = $importer->import($diagram);

        $warning = $this->findWarningByContextValue($result['warnings'] ?? [], 'dsl_version', '2.1');

        self::assertNotNull($warning);
        self::assertSame('EK-WARN-033', $warning['ek_code'] ?? null);
        self::assertSame('1.0.0', $warning['context']['engine_version'] ?? null);
    }

    public function testMermaidImporterWarnsOnSchemaVersionCompatibility(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: demo_flow
  %% lang: es
  %% root: A
  A[Inicio]
  B((Fin))
  A --> B
MERMAID;

        $importer = new MermaidImporter(engineVersion: '1.0.0', schemaVersion: '2.1');
        $result = $importer->import($diagram);

        $warning = $this->findWarningByContextValue($result['warnings'] ?? [], 'schema_version', '2.1');

        self::assertNotNull($warning);
        self::assertSame('EK-WARN-033', $warning['ek_code'] ?? null);
        self::assertSame('1.0.0', $warning['context']['engine_version'] ?? null);
    }

    /**
     * @param array<int, array<string, mixed>> $warnings
     * @return array<string, mixed>|null
     */
    private function findWarningByContextValue(array $warnings, string $key, string $value): ?array
    {
        foreach ($warnings as $warning) {
            if (!is_array($warning)) {
                continue;
            }
            $context = $warning['context'] ?? null;
            if (!is_array($context)) {
                continue;
            }
            if (($context[$key] ?? null) === $value) {
                return $warning;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $graphOverrides
     * @return array<string, mixed>
     */
    private function baseSchemaPayload(array $graphOverrides = []): array
    {
        $graph = array_merge([
            'code' => 'demo_flow',
            'startNode' => 1,
            'version' => '1.0.0',
        ], $graphOverrides);

        return [
            'graph' => $graph,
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
                    'type' => 'redirect',
                    'label' => 'Ir',
                    'url' => 'https://example.com',
                ],
            ],
        ];
    }
}
