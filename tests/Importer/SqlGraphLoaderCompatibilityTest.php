<?php

declare(strict_types=1);

use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

require_once __DIR__ . '/../Domain/bootstrap.php';

final class SqlGraphLoaderCompatibilityTest extends TestCase
{
    public function testSqlLoaderPropagatesVersionsFromGraphRow(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->createSchema($pdo);
        $this->seedGraph($pdo, '1.0.0', '1.0', '1.0');

        $loader = new SqlGraphLoader(
            new SqlGraphRepository($pdo),
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
        );

        $graph = $loader->load(1);

        self::assertSame('1.0.0', $graph->graphVersion);
        self::assertSame('1.0', $graph->dslVersion);
        self::assertSame('1.0', $graph->schemaVersion);
    }

    public function testSqlLoaderStrictModeRejectsDslCompatibilityWarning(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->createSchema($pdo);
        $this->seedGraph($pdo, '1.0.0', '2.0', '1.0');

        $loader = new SqlGraphLoader(
            new SqlGraphRepository($pdo),
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::STRICT,
        );

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('DSL version is incompatible with strict mode.');

        $loader->load(1);
    }

    private function createSchema(PDO $pdo): void
    {
        SqlGraphFixture::createSchema($pdo);
    }

    private function seedGraph(PDO $pdo, string $graphVersion, string $dslVersion, string $schemaVersion): void
    {
        $stmt = $pdo->prepare('INSERT INTO graphs (id, code, root_node_id, graph_version, dsl_version, schema_version) VALUES (1, :code, 1, :graph_version, :dsl_version, :schema_version)');
        $stmt->execute([
            'code' => 'graph-1',
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'schema_version' => $schemaVersion,
        ]);

        $pdo->exec('INSERT INTO graph_nodes (id, graph_id, is_terminal, sort_order) VALUES (1, 1, 0, 0)');
        $pdo->exec('INSERT INTO graph_nodes (id, graph_id, is_terminal, sort_order) VALUES (2, 1, 1, 1)');
        $pdo->exec('INSERT INTO graph_edges (id, graph_id, from_node_id, to_node_id, sort_order) VALUES (10, 1, 1, 2, 0)');
        $pdo->exec("INSERT INTO graph_edge_labels (edge_id, graph_id, lang, text, sort_order) VALUES (10, 1, 'es', 'Continuar', 0)");
        $pdo->exec("INSERT INTO graph_node_metadata (id, graph_id, node_id, lang, title, subtitle, description, sort_order) VALUES (1, 1, 1, 'es', 'Inicio', '', '', 0)");
        $pdo->exec("INSERT INTO graph_node_metadata (id, graph_id, node_id, lang, title, subtitle, description, sort_order) VALUES (2, 1, 2, 'es', 'Fin', '', '', 1)");
        $pdo->exec("INSERT INTO graph_terminal_outputs (graph_id, node_id, type, url, label, open_behavior, lang, content, sort_order) VALUES (1, 2, 'redirect', 'https://example.com', 'Abrir', 'new_tab', 'es', NULL, 0)");
    }
}
