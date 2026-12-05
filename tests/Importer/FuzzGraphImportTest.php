<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';
require_once __DIR__ . '/FuzzGraphFactory.php';

final class FuzzGraphImportTest extends TestCase
{
    public function testValidationPipelineAcceptsRandomValidGraphs(): void
    {
        foreach ([11, 22, 33, 44, 55] as $seed) {
            $factory = new FuzzGraphFactory($seed);
            $data = $factory->rawGraphData(true);

            GraphValidationPipeline::default(
                engineVersion: '1.0.0',
                compatibilityMode: CompatibilityMode::LOOSE,
            )->validate($data);
        }

        self::assertTrue(true);
    }

    public function testValidationPipelineRejectsRandomInvalidGraphs(): void
    {
        foreach ([101, 102, 103, 104] as $seed) {
            $factory = new FuzzGraphFactory($seed);
            $data = $factory->rawGraphData(false);

            try {
                GraphValidationPipeline::default(
                    engineVersion: '1.0.0',
                    compatibilityMode: CompatibilityMode::LOOSE,
                )->validate($data);
                self::fail('Expected invalid graph validation failure');
            } catch (GraphValidationException $exception) {
                self::assertStringStartsWith('EK-GRAPH-', $exception->ekCode);
            }
        }
    }

    public function testSchemaImporterHandlesRandomGraphs(): void
    {
        foreach ([201, 202, 203] as $seed) {
            $factory = new FuzzGraphFactory($seed);
            $graph = (new SchemaImporter())->importJson($factory->schemaPayload(true));

            self::assertInstanceOf(Graph::class, $graph);
        }

        foreach ([301, 302] as $seed) {
            $factory = new FuzzGraphFactory($seed);

            $this->assertInvalidImport(function () use ($factory): void {
                (new SchemaImporter())->importJson($factory->schemaPayload(false));
            });
        }
    }

    public function testDslGraphLoaderHandlesRandomInputs(): void
    {
        foreach ([401, 402] as $seed) {
            $factory = new FuzzGraphFactory($seed);
            $graph = (new DslGraphLoader())->load($factory->dslSource());

            self::assertInstanceOf(Graph::class, $graph);
        }

        $this->assertInvalidImport(function (): void {
            (new DslGraphLoader())->load('');
        });
    }

    public function testMermaidImporterHandlesRandomInputs(): void
    {
        foreach ([501, 502] as $seed) {
            $factory = new FuzzGraphFactory($seed);
            $payload = (new MermaidImporter(engineVersion: '1.0.0'))->import($factory->mermaidDiagram(true));

            self::assertIsArray($payload);
            self::assertArrayHasKey('graph_code', $payload);
        }

        foreach ([601, 602] as $seed) {
            $factory = new FuzzGraphFactory($seed);

            $this->assertInvalidImport(function () use ($factory): void {
                (new MermaidImporter(engineVersion: '1.0.0'))->import($factory->mermaidDiagram(false));
            });
        }
    }

    private function assertInvalidImport(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected importer failure.');
        } catch (GraphValidationException | ImporterParseException $exception) {
            self::assertTrue(true);
        } catch (ExecKernelException $exception) {
            self::assertStringStartsWith('EK-LOADER-00', $exception->ekCode);
        }
    }
}
