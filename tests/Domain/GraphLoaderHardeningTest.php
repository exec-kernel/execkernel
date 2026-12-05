<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class GraphLoaderHardeningTest extends TestCase
{
    public function testLoaderAcceptsNumericIds(): void
    {
        $graph = (new ArrayGraphLoader($this->basePayload()))->load('graph-1');

        self::assertInstanceOf(Graph::class, $graph);
        self::assertSame('graph-1', $graph->graphCode);
    }

    public function testLoaderRejectsNonNumericNodeId(): void
    {
        $payload = $this->basePayload();
        $payload['nodes'][0]['id'] = '1';

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsNonNumericEdgeId(): void
    {
        $payload = $this->basePayload();
        $payload['edges'][0]['id'] = '10';

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsMissingEdgeEndpoints(): void
    {
        $payload = $this->basePayload();
        unset($payload['edges'][0]['to']);

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsNullToOnNonTerminalNode(): void
    {
        $payload = $this->basePayload();
        $payload['edges'][0]['to'] = null;

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderAcceptsValidLabelLanguageFormat(): void
    {
        $payload = $this->basePayload();
        $payload['labels'][0]['lang'] = 'es-ES';
        $payload['default_lang'] = 'es-ES';
        $payload['allowed_langs'] = ['es-ES'];

        $graph = (new ArrayGraphLoader($payload))->load('graph-1');

        self::assertSame('es-ES', $graph->defaultLang);
    }

    public function testLoaderRejectsInvalidLabelLanguageFormat(): void
    {
        $payload = $this->basePayload();
        $payload['labels'][0]['lang'] = 'es-es';
        $payload['allowed_langs'] = ['es-es'];

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderAcceptsOutputsWithoutLabel(): void
    {
        $payload = $this->basePayload();
        unset($payload['outputs'][0]['label']);
        $graph = (new ArrayGraphLoader($payload))->load('graph-1');
        self::assertNull($graph->outputsByNode[2][0]->label);
    }

    public function testLoaderRejectsOutputsMissingUrl(): void
    {
        $payload = $this->basePayload();
        unset($payload['outputs'][0]['url']);

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsOrphanEdges(): void
    {
        $payload = $this->basePayload();
        $payload['edges'][0]['to'] = 99;

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsOutputsWithoutNode(): void
    {
        $payload = $this->basePayload();
        $payload['outputs'][0]['node_id'] = 99;

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-1');
    }

    public function testLoaderRejectsCycleWithoutRoot(): void
    {
        $payload = [
            'graph_id' => 2,
            'graph_code' => 'graph-2',
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
                ['id' => 12, 'from' => 2, 'to' => 3],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Ir a 2'],
                ['edge_id' => 11, 'lang' => 'es', 'text' => 'Volver'],
                ['edge_id' => 12, 'lang' => 'es', 'text' => 'Salir'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Ciclo'],
                ['id' => 3, 'node_id' => 3, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 3, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Finalizar'],
            ],
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-2');
    }

    public function testLoaderRejectsIrreversibleCycle(): void
    {
        $payload = [
            'graph_id' => 3,
            'graph_code' => 'graph-3',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Ir a 2'],
                ['edge_id' => 11, 'lang' => 'es', 'text' => 'Volver'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Ciclo'],
            ],
            'outputs' => [],
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];

        $this->expectException(InvalidGraphStructureException::class);

        (new ArrayGraphLoader($payload))->load('graph-3');
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(): array
    {
        return [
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
            'default_lang' => 'es',
            'allowed_langs' => ['es'],
        ];
    }
}
