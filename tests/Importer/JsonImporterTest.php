<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';
require_once __DIR__ . '/ImporterTestHelper.php';

final class JsonImporterTest extends TestCase
{
    public function testPayloadRoundTripThroughJsonLoader(): void
    {
        $importer = new MermaidImporter(engineVersion: '1.0.0');
        $payload = $importer->import(ImporterTestHelper::sampleMermaidDiagram());

        $json = json_encode($payload);
        self::assertNotFalse($json);

        $graph = (new JsonGraphLoader())->load($json);
        self::assertSame($payload['graph_code'], $graph->graphCode);
        self::assertCount(3, $graph->nodesById);
    }
}
