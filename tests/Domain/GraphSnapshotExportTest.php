<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Versioning\Pipeline\InMemoryGraphSnapshotProvider;
use ExecKernel\Infrastructure\Versioning\Pipeline\SnapshotExportStage;
use PHPUnit\Framework\TestCase;

final class GraphSnapshotExportTest extends TestCase
{
    public function testSnapshotProviderIncludesVersioningAndWarnings(): void
    {
        $provider = $this->buildProvider(['deprecated']);

        $snapshot = $provider->snapshot('flow-export', '1.0.0');

        self::assertSame('1.0.0', $snapshot['engine_version']);
        self::assertSame('1.0.0', $snapshot['graph_version']);
        self::assertSame('2.1', $snapshot['dsl_version']);
        self::assertSame('1.0', $snapshot['schema_version']);
        self::assertSame('1.0.0', $snapshot['sdk_version']);
        self::assertSame('v1', $snapshot['api_version']);
        self::assertSame(['deprecated'], $snapshot['version_tags']);

        $warnings = $snapshot['warnings'] ?? [];
        self::assertCount(2, $warnings);
        self::assertNotNull($this->findWarningByContextValue($warnings, 'graph_code', 'flow-export'));
        self::assertNotNull($this->findWarningByContextValue($warnings, 'dsl_version', '2.1'));
    }

    public function testSnapshotExportStageIncludesVersionTagsAndWarnings(): void
    {
        $provider = $this->buildProvider(['deprecated']);

        $stage = new SnapshotExportStage(provider: $provider);
        $export = $stage->export(new UpgradeExportRequest('flow-export', '1.0.0'));

        $snapshot = $export->graphSnapshot;
        self::assertSame(['deprecated'], $snapshot['version_tags']);
        self::assertCount(2, $snapshot['warnings'] ?? []);
        self::assertSame('1.0.0', $snapshot['sdk_version']);
        self::assertSame('v1', $snapshot['api_version']);
    }

    public function testSchemaVersionIsPreservedFromLoaderToSnapshot(): void
    {
        $payload = [
            'graph_id' => 7,
            'graph_code' => 'flow-schema',
            'graph_version' => '1.0.0',
            'dsl_version' => '2.1',
            'schema_version' => '1.1',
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
                    'type' => 'redirect',
                    'label' => 'Ir',
                    'url' => 'https://example.test',
                ],
            ],
            'conditions' => [],
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        $graph = (new ArrayGraphLoader($payload))->load(7);

        self::assertSame('1.1', $graph->schemaVersion);

        $rawGraph = new RawGraphData(
            rootNodeId: 1,
            graphCode: 'flow-schema',
            nodes: $payload['nodes'],
            edges: $payload['edges'],
            labels: $payload['labels'],
            metadata: $payload['metadata'],
            outputs: $payload['outputs'],
            conditions: $payload['conditions'],
            graphVersion: $graph->graphVersion,
            dslVersion: $graph->dslVersion,
            defaultLang: $payload['default_lang'],
            allowedLangs: $payload['allowed_langs'],
            schemaVersion: $graph->schemaVersion,
        );

        $provider = new InMemoryGraphSnapshotProvider(
            graphsByCode: ['flow-schema' => $rawGraph],
            engineVersion: '1.0.0',
            schemaVersion: null,
        );

        $snapshot = $provider->snapshot('flow-schema', '1.0.0');

        self::assertSame('1.1', $snapshot['schema_version']);
    }

    /**
     * @param array<int, string> $versionTags
     */
    private function buildProvider(array $versionTags): InMemoryGraphSnapshotProvider
    {
        $rawGraph = new RawGraphData(
            rootNodeId: 1,
            graphCode: 'flow-export',
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            labels: [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            metadata: [
                ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            outputs: [
                [
                    'node_id' => 2,
                    'type' => 'redirect',
                    'label' => 'Ir',
                    'url' => 'https://example.test',
                ],
            ],
            conditions: [],
            graphVersion: '1.0.0',
            dslVersion: '2.1',
            defaultLang: 'es',
            allowedLangs: ['es'],
            schemaVersion: '1.0',
        );

        return new InMemoryGraphSnapshotProvider(
            graphsByCode: ['flow-export' => $rawGraph],
            engineVersion: '1.0.0',
            schemaVersion: '1.0',
            sdkVersion: '1.0.0',
            apiVersion: 'v1',
            versionTagsByGraph: ['flow-export' => $versionTags],
        );
    }

    /**
     * @param array<int, array<string, mixed>> $warnings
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
            if (($context[$key] ?? null) === $value && ($warning['ek_code'] ?? null) === 'EK-WARN-033') {
                return $warning;
            }
        }

        return null;
    }
}
