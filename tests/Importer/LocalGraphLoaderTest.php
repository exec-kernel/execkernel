<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use PHPUnit\Framework\TestCase;

final class LocalGraphLoaderTest extends TestCase
{
    public function testLocalGraphLoaderLoadsFromRepositoryPayload(): void
    {
        $payload = $this->buildPayload('graph-repo', 11);
        $loader = new LocalGraphLoader(graphRepository: ['graph-repo' => $payload]);

        $graph = $loader->load('graph-repo');

        self::assertSame('graph-repo', $graph->graphCode);
        self::assertSame(11, $graph->graphId);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertArrayHasKey(10, $graph->edgesById);
    }

    public function testLocalGraphLoaderLoadsFromJsonFile(): void
    {
        $payload = $this->buildPayload('graph-file', 21);
        $dir = sys_get_temp_dir() . '/execkernel_local_loader_' . bin2hex(random_bytes(4));
        $path = $dir . '/graph-file.json';

        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, json_encode($payload));

        $loader = new LocalGraphLoader(basePath: $dir);
        $graph = $loader->load('graph-file');

        self::assertSame('graph-file', $graph->graphCode);
        self::assertSame(21, $graph->graphId);

        unlink($path);
        rmdir($dir);
    }

    public function testLocalGraphLoaderFindsJsonByGraphId(): void
    {
        $fixturesPath = __DIR__ . '/fixtures';
        $loader = new LocalGraphLoader(basePath: $fixturesPath);

        $graph = $loader->load(1001);

        self::assertSame('wizard-demo', $graph->graphCode);
        self::assertSame(1001, $graph->graphId);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertArrayHasKey(10, $graph->edgesById);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(string $graphCode, int $graphId): array
    {
        return [
            'graph_id' => $graphId,
            'graph_code' => $graphCode,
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
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio', 'subtitle' => null, 'description' => null],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin', 'subtitle' => null, 'description' => null],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'content', 'label' => 'Final', 'content' => 'Ok', 'lang' => 'es'],
            ],
            'conditions' => [],
        ];
    }
}
