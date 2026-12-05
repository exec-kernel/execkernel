<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

require_once __DIR__ . '/bootstrap.php';

final class SqlGraphLoaderTest extends TestCase
{
    public function testSqlGraphLoaderLoadsGraphFromSqlite(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->createSchema($pdo);
        $this->seedGraph($pdo);

        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
        $graph = $loader->load('graph-1');

        self::assertInstanceOf(Graph::class, $graph);
        self::assertSame('graph-1', $graph->graphCode);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertArrayHasKey(2, $graph->nodesById);
        self::assertSame('Inicio', $graph->metadataByNode[1]['es']->title);
        self::assertSame('Continuar', $graph->labelsByEdge[10]['es']->text);
        self::assertCount(1, $graph->outputsByNode[2]);
        self::assertSame('redirect', $graph->outputsByNode[2][0]->type);
    }

    public function testSqlGraphLoaderRejectsUnknownGraph(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->createSchema($pdo);

        $this->expectException(GraphValidationException::class);

        (new SqlGraphLoader(new SqlGraphRepository($pdo)))->load('missing');
    }

    private function createSchema(PDO $pdo): void
    {
        SqlGraphFixture::createSchema($pdo);
    }

    private function seedGraph(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO graphs (id, code, root_node_id) VALUES (1, 'graph-1', 1)");
        $pdo->exec('INSERT INTO graph_nodes (id, graph_id, is_terminal, sort_order) VALUES (1, 1, 0, 0)');
        $pdo->exec('INSERT INTO graph_nodes (id, graph_id, is_terminal, sort_order) VALUES (2, 1, 1, 1)');
        $pdo->exec('INSERT INTO graph_edges (id, graph_id, from_node_id, to_node_id, sort_order) VALUES (10, 1, 1, 2, 0)');
        $pdo->exec("INSERT INTO graph_edge_labels (edge_id, graph_id, lang, text, sort_order) VALUES (10, 1, 'es', 'Continuar', 0)");
        $pdo->exec("INSERT INTO graph_node_metadata (id, graph_id, node_id, lang, title, subtitle, description, sort_order) VALUES (1, 1, 1, 'es', 'Inicio', '', '', 0)");
        $pdo->exec("INSERT INTO graph_node_metadata (id, graph_id, node_id, lang, title, subtitle, description, sort_order) VALUES (2, 1, 2, 'es', 'Fin', '', '', 1)");
        $pdo->exec("INSERT INTO graph_terminal_outputs (graph_id, node_id, type, url, label, open_behavior, lang, content, sort_order) VALUES (1, 2, 'redirect', 'https://example.com', 'Abrir', 'new_tab', 'es', NULL, 0)");
    }
}
