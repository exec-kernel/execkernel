<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class JsonLoaderTest extends TestCase
{
    public function testJsonLoaderBuildsGraphFromFile(): void
    {
        $schema = [
            'graph_id' => 10,
            'graph_code' => 'graph-10',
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
                    'url' => 'https://example.com',
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
        ];

        $json = json_encode($schema);
        self::assertNotFalse($json);

        $path = tempnam(sys_get_temp_dir(), 'ek-json-');
        self::assertNotFalse($path);
        file_put_contents($path, $json);

        try {
            $graph = (new JsonGraphLoader())->load($path);
        } finally {
            unlink($path);
        }

        self::assertInstanceOf(Graph::class, $graph);
        self::assertSame('graph-10', $graph->graphCode);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertCount(1, $graph->edgesFrom[1]);
        self::assertSame('Continuar', $graph->labelsByEdge[10]['es']->text);
    }

    public function testJsonLoaderRejectsInvalidContent(): void
    {
        $this->expectException(ImporterParseException::class);

        (new JsonGraphLoader())->load('not-json');
    }

    public function testJsonLoaderStrictModeRejectsIncompatibleGraphVersion(): void
    {
        $schema = [
            'graph_id' => 10,
            'graph_code' => 'graph-10',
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
                    'url' => 'https://example.com',
                    'label' => 'Finalizar',
                    'content' => 'Listo',
                ],
            ],
            'graph_version' => '2.0.0',
            'dsl_version' => '1.0',
            'schema_version' => '1.0',
        ];

        $json = json_encode($schema);
        self::assertNotFalse($json);

        $loader = new JsonGraphLoader(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::STRICT,
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the engine.');

        $loader->load($json);
    }
}
