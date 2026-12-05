<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\LoaderInvalidArrayException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ArrayExecKernelLogger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class GraphLoadingTest extends TestCase
{
    public function testArrayGraphLoaderBuildsIndexes(): void
    {
        $payload = [
            'graph_id' => 1,
            'graph_code' => 'graph-1',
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
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'conditions' => [
                [
                    'edge_id' => 10,
                    'rule' => 'context_value',
                    'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
                ],
            ],
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        $loader = new ArrayGraphLoader($payload);
        $graph = $loader->load('graph-1');

        self::assertInstanceOf(Graph::class, $graph);
        self::assertSame('graph-1', $graph->graphCode);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertArrayHasKey(10, $graph->edgesById);
        self::assertCount(1, $graph->edgesFrom[1]);
        self::assertArrayHasKey('es', $graph->labelsByEdge[10]);
        self::assertSame('Continuar', $graph->labelsByEdge[10]['es']->text);
        self::assertSame('Inicio', $graph->metadataByNode[1]['es']->title);
        self::assertCount(1, $graph->outputsByNode[2]);
        self::assertCount(1, $graph->conditionsByEdge[10]);
    }

    public function testArrayGraphLoaderRejectsLabelWithMissingEdge(): void
    {
        $payload = [
            'graph_id' => 2,
            'graph_code' => 'graph-2',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 99, 'lang' => 'es', 'text' => 'Ir'],
            ],
            'metadata' => [
                ['id' => 3, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 4, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
        ];

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-2');
    }

    public function testArrayGraphLoaderRejectsBrokenEdgeReference(): void
    {
        $payload = [
            'graph_id' => 3,
            'graph_code' => 'graph-3',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
        ];

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-3');
    }

    public function testArrayGraphLoaderLogsGraphLoaded(): void
    {
        $payload = [
            'graph_id' => 4,
            'graph_code' => 'graph-4',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 20, 'from' => 1, 'to' => 2],
            ],
            'labels' => [],
            'metadata' => [],
            'outputs' => [],
            'conditions' => [],
            'default_lang' => 'es',
            'allowed_langs' => ['es', 'en'],
        ];

        $logger = new ArrayExecKernelLogger();
        $loader = new ArrayGraphLoader($payload, null, null, null, $logger);

        $graph = $loader->load('graph-4');

        $entries = $logger->entries();
        $log = end($entries);

        self::assertIsArray($log);
        self::assertSame('debug', $log['level']);
        self::assertSame('Graph loaded', $log['message']);
        self::assertSame(ArrayGraphLoader::class, $log['context']['loader']);
        self::assertSame($graph->graphId, $log['context']['flow_id']);
        self::assertSame(count($graph->nodesById), $log['context']['nodes_count']);
        self::assertSame(count($graph->edgesById), $log['context']['edges_count']);
        self::assertSame(['es', 'en'], $log['context']['languages']);
    }

    public function testArrayGraphLoaderAllowsOptionalCollections(): void
    {
        $payload = [
            'graph_id' => 5,
            'graph_code' => 'graph-5',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 30, 'from' => 1, 'to' => 2],
            ],
            'default_lang' => 'es',
            'allowed_langs' => ['es', 'en'],
        ];

        $graph = (new ArrayGraphLoader($payload))->load('graph-5');

        self::assertSame([], $graph->labelsByEdge[30]);
        self::assertSame([], $graph->metadataByNode[1]);
        self::assertSame([], $graph->outputsByNode[2]);
        self::assertSame(['es', 'en'], $graph->allowedLangs);
    }

    public function testArrayGraphLoaderRejectsMissingNodeList(): void
    {
        $payload = [
            'graph_id' => 6,
            'graph_code' => 'graph-6',
            'edges' => [
                ['id' => 40, 'from' => 1, 'to' => 2],
            ],
        ];

        $this->expectException(LoaderInvalidArrayException::class);

        (new ArrayGraphLoader($payload))->load('graph-6');
    }

    public function testArrayGraphLoaderRejectsMissingEdgeList(): void
    {
        $payload = [
            'graph_id' => 7,
            'graph_code' => 'graph-7',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
            ],
        ];

        $this->expectException(LoaderInvalidArrayException::class);

        (new ArrayGraphLoader($payload))->load('graph-7');
    }
}
