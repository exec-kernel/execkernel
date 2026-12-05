<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

require_once __DIR__ . '/bootstrap.php';

final class SqlGraphLoaderWebhookTest extends TestCase
{
    public function testSqlGraphLoaderBuildsWebhookIndexes(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->createSchema($pdo);
        $this->seedGraph($pdo);

        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
        $graph = $loader->load(1);

        self::assertInstanceOf(Graph::class, $graph);
        self::assertSame([
            [
                'url' => 'https://example.com/graph',
                'events' => ['execkernel.node.enter'],
                'secret' => 'graph-secret',
            ],
        ], $graph->graphWebhooks);

        self::assertArrayHasKey(2, $graph->webhooksByNode);
        self::assertSame([
            [
                'url' => 'https://example.com/node',
                'events' => ['execkernel.node.terminal'],
                'secret' => 'node-secret',
            ],
        ], $graph->webhooksByNode[2]);

        self::assertArrayHasKey(10, $graph->webhooksByEdge);
        self::assertSame([
            [
                'url' => 'https://example.com/edge',
                'events' => ['execkernel.edge.traverse'],
                'secret' => 'edge-secret',
            ],
        ], $graph->webhooksByEdge[10]);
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

        $graphEvents = json_encode(['execkernel.node.enter'], JSON_THROW_ON_ERROR);
        $nodeEvents = json_encode(['execkernel.node.terminal'], JSON_THROW_ON_ERROR);
        $edgeEvents = json_encode(['execkernel.edge.traverse'], JSON_THROW_ON_ERROR);

        $stmt = $pdo->prepare('INSERT INTO graph_webhooks (graph_id, url, events, secret, sort_order) VALUES (1, :url, :events, :secret, 0)');
        $stmt->execute([
            'url' => 'https://example.com/graph',
            'events' => $graphEvents,
            'secret' => 'graph-secret',
        ]);

        $stmt = $pdo->prepare('INSERT INTO graph_node_webhooks (graph_id, node_id, url, events, secret, sort_order) VALUES (1, 2, :url, :events, :secret, 0)');
        $stmt->execute([
            'url' => 'https://example.com/node',
            'events' => $nodeEvents,
            'secret' => 'node-secret',
        ]);

        $stmt = $pdo->prepare('INSERT INTO graph_edge_webhooks (graph_id, edge_id, url, events, secret, sort_order) VALUES (1, 10, :url, :events, :secret, 0)');
        $stmt->execute([
            'url' => 'https://example.com/edge',
            'events' => $edgeEvents,
            'secret' => 'edge-secret',
        ]);
    }
}
