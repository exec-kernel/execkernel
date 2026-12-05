<?php

declare(strict_types=1);

use ExecKernel\Exception\MermaidSyntaxError;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';
require_once __DIR__ . '/ImporterTestHelper.php';

final class MermaidImporterTest extends TestCase
{
    public function testParsesDiagramAndBuildsGraphPayload(): void
    {
        $importer = new MermaidImporter(engineVersion: '1.0.0', generateDsl: true);
        $result = $importer->import(ImporterTestHelper::sampleMermaidDiagram());

        self::assertSame('onboarding_v1', $result['graph_code']);
        self::assertSame(['es', 'en'], $result['allowed_langs']);
        self::assertCount(3, $result['nodes']);
        self::assertCount(2, $result['edges']);
        self::assertNotEmpty($result['metadata']);
        self::assertNotEmpty($result['outputs']);
        self::assertNotEmpty($result['conditions']);
        self::assertSame('A', $result['root']);
        self::assertArrayHasKey('dsl', $result);

        $graph = ImporterTestHelper::loadGraphFromPayload($result);
        self::assertSame('onboarding_v1', $graph->graphCode);
        self::assertCount(3, $graph->nodesById);
        self::assertCount(1, $graph->outputsByNode[$result['mermaid_id_map']['C']] ?? []);
    }

    public function testPayloadIsArrayGraphLoaderCompatible(): void
    {
        $payload = (new MermaidImporter(engineVersion: '1.0.0'))->import(
            ImporterTestHelper::sampleMermaidDiagram()
        );

        self::assertArrayHasKey('graph_code', $payload);
        self::assertArrayHasKey('nodes', $payload);
        self::assertArrayHasKey('edges', $payload);
        self::assertArrayHasKey('labels', $payload);
        self::assertArrayHasKey('metadata', $payload);
        self::assertArrayHasKey('outputs', $payload);
        self::assertArrayHasKey('conditions', $payload);

        $edge = $payload['edges'][0] ?? [];
        self::assertArrayHasKey('from', $edge);
        self::assertArrayHasKey('to', $edge);
        self::assertArrayNotHasKey('fromNode', $edge);
        self::assertArrayNotHasKey('toNode', $edge);

        $graph = (new ArrayGraphLoader($payload))->load($payload['graph_code']);
        self::assertSame($payload['graph_code'], $graph->graphCode);
    }

    public function testRejectsDiagramsWithoutLanguages(): void
    {
        $this->expectException(MermaidSyntaxError::class);

        $diagram = "flowchart TD\nA-->B";
        (new MermaidImporter(engineVersion: '1.0.0'))->import($diagram);
    }

    public function testParsesInlineTimeDslConditions(): void
    {
        $diagram = <<<DIAGRAM
flowchart TD
  %% flow: onboarding_v1
  %% lang: es
  %% root: A
  %% edge_cond: A->B when time { hours 08:00-14:00; weekdays mon }

  A[Start]
  B((End))

  A --> B
DIAGRAM;

        $importer = new MermaidImporter(engineVersion: '1.0.0');
        $result = $importer->import($diagram);

        self::assertCount(1, $result['conditions']);
        $condition = $result['conditions'][0];
        self::assertSame('time_window', $condition['rule']);
        self::assertSame('08:00', $condition['params']['start_time']);
        self::assertSame(['monday'], $condition['params']['weekdays']);
    }

    public function testParsesInlineCronDslConditions(): void
    {
        $diagram = <<<DIAGRAM
flowchart TD
  %% flow: onboarding_v1
  %% lang: es
  %% root: A
  %% edge_cond: A->B when time { cron "0 8 * * mon-fri" }

  A[Start]
  B((End))

  A --> B
DIAGRAM;

        $importer = new MermaidImporter(engineVersion: '1.0.0');
        $result = $importer->import($diagram);

        self::assertCount(1, $result['conditions']);
        $condition = $result['conditions'][0];
        self::assertSame('cron', $condition['rule']);
        self::assertSame('0 8 * * mon-fri', $condition['params']['expression']);
    }

    public function testParsesCommentedTimeBlocks(): void
    {
        $diagram = <<<DIAGRAM
flowchart TD
  %% flow: onboarding_v1
  %% lang: es
  %% root: A

  A[Start]
  B((End))

  A --> B
  %% edge 1 time {
  %%   only.today
  %% }
DIAGRAM;

        $importer = new MermaidImporter(engineVersion: '1.0.0', timeDslParser: new \ExecKernel\Infrastructure\Importer\TimeDslParser('2025-05-03'));
        $result = $importer->import($diagram);

        self::assertCount(1, $result['conditions']);
        $condition = $result['conditions'][0];
        self::assertSame('time_window', $condition['rule']);
        self::assertSame('2025-05-03', $condition['params']['start_date']);
        self::assertSame('2025-05-03', $condition['params']['end_date']);
    }

    public function testIncludesVersionMetadataInPayload(): void
    {
        $diagram = <<<DIAGRAM
flowchart TD
  %% flow: versioned_flow
  %% lang: es
  %% root: A
  %% dsl_version: 2.1

  A[Inicio]
  B((Fin))

  A --> B
DIAGRAM;

        $importer = new MermaidImporter(
            engineVersion: '1.0.0',
            schemaVersion: '1.2',
            sdkVersion: '3.4.5',
        );
        $result = $importer->import($diagram);

        self::assertSame('1.0.0', $result['engine_version']);
        self::assertSame('1.2', $result['schema_version']);
        self::assertSame('2.1', $result['dsl_version']);
        self::assertSame('3.4.5', $result['sdk_version']);
        self::assertMatchesRegularExpression('/^\\d+\\.\\d+\\.\\d+$/', $result['engine_version']);
        self::assertMatchesRegularExpression('/^\\d+\\.\\d+\\.\\d+$/', $result['sdk_version']);
    }
}
