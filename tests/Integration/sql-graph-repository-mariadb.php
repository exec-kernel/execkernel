<?php

declare(strict_types=1);

/*
 * Opt-in integration audit. Requires a dedicated, initially empty
 * execkernel_audit database. No default connection or production migration.
 */
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

$dsn = getenv('EK_SQL_AUDIT_DSN');
$password = getenv('EK_SQL_AUDIT_PASSWORD');
if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:') || $password === false) {
    throw new RuntimeException('Explicit dedicated MariaDB audit DSN/password required.');
}
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>true];
$reader = new GraphAuditCountingPdo($dsn,'root',$password,$options);
$writer = new PDO($dsn,'root',$password,$options);
if ($reader->query('SELECT DATABASE()')->fetchColumn() !== 'execkernel_audit'
    || $reader->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Audit requires an empty execkernel_audit database.');
}
$checks = 0;
function check(bool $ok, string $name): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('Failed: '.$name);
    }
    ++$checks;
    echo "OK: $name\n";
}
echo 'Server: '.$reader->query('SELECT VERSION()')->fetchColumn()."\n";
SqlGraphFixture::createSchema($reader);
$p = SqlGraphFixture::richPayload();
SqlGraphFixture::insertPayload($reader,$p);
$other = $p;
$other['graph_id'] = 43;
$other['graph_code'] = 'Repo-roundtrip';
$other['metadata'][0]['title'] = 'Other graph';
SqlGraphFixture::insertPayload($reader,$other);
$loader = new SqlGraphLoader(new SqlGraphRepository($reader), allowedCustomHandlers:['audit_handler']);
$expected = (new ArrayGraphLoader($p,allowedCustomHandlers:['audit_handler']))->load($p['graph_code']);
$graph = $loader->load($p['graph_code']);
$emitter = new FlowDslExporter();
check($graph == $expected, 'complete graph equality with real PDO MySQL');
check($emitter->export($graph) === $emitter->export($expected), 'exact canonical reexport and order');
check(GraphChecksumCalculator::calculate($graph) === GraphChecksumCalculator::calculate($expected), 'checksum parity');
check($reader->selectCount === 10, '10 SELECT queries');
check($loader->load('Repo-roundtrip')->metadataByNode[20]['en']->title === 'Other graph', 'case-exact identity and graph-local IDs');
check(!$reader->inTransaction(), 'no open transaction after reads');

$reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$writes = 0;
$reader->beforeSelect = static function (string $query) use ($writer,&$writes): void {
    if ($writes === 0 && str_contains($query,'FROM graph_nodes')) {
        ++$writes;
        $writer->beginTransaction();
        $writer->exec("UPDATE graphs SET graph_version='1.2.4' WHERE id=42");
        $writer->exec("UPDATE graph_node_metadata SET title='New revision' WHERE graph_id=42 AND id=907");
        $writer->exec("UPDATE graph_edge_labels SET text='New label' WHERE graph_id=42 AND edge_id=305 AND lang='en'");
        $writer->commit();
    }
};
$old = $loader->load($p['graph_code']);
check($writes === 1, 'concurrent independent writer committed');
check($old->graphVersion === '1.2.3' && $old->metadataByNode[20]['en']->title === 'Start'
    && $old->labelsByEdge[305]['en']->text === 'Finish', 'repeatable read despite READ COMMITTED session default');
$reader->beforeSelect = null;
$new = $loader->load($p['graph_code']);
check($new->graphVersion === '1.2.4' && $new->metadataByNode[20]['en']->title === 'New revision'
    && $new->labelsByEdge[305]['en']->text === 'New label', 'next read sees complete committed revision');
$writer->exec("UPDATE graph_node_webhooks SET node_id=999 WHERE graph_id=42");
try {
    $loader->load($p['graph_code']);
    throw new RuntimeException('Orphan webhook was accepted.');
} catch (ExecKernelException $e) {
    check(!$reader->inTransaction(), 'corrupt definition rejected and transaction released');
}
echo "MariaDB audit: $checks checks passed\n";
