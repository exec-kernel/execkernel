<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\LoaderInvalidArrayException;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\GraphRepositoryInterface;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

final class SqlGraphRepositoryAuditTest extends TestCase
{
    private static function pdo(string $dsn = 'sqlite::memory:'): GraphAuditCountingPdo
    {
        return new GraphAuditCountingPdo($dsn, options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    }

    private static function load(PDO $pdo, string|int $code): Graph
    {
        return (new SqlGraphLoader(new SqlGraphRepository($pdo),allowedCustomHandlers:['audit_handler']))->load($code);
    }

    public function testCompleteSqlGraphEqualsArrayJsonAndFlowDslWithExactOrder(): void
    {
        $p = SqlGraphFixture::richPayload();
        $pdo = self::pdo();
        SqlGraphFixture::createSchema($pdo);
        SqlGraphFixture::insertPayload($pdo,$p);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES,true);
        $expected = (new ArrayGraphLoader($p,allowedCustomHandlers:['audit_handler']))->load($p['graph_code']);
        $json = (new JsonGraphLoader(allowedCustomHandlers:['audit_handler']))->load(json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        $emitter = new FlowDslExporter();
        $dsl = (new DslGraphLoader(allowedCustomHandlers:['audit_handler']))->load($emitter->export($expected));
        $sql = self::load($pdo,$p['graph_code']);
        foreach ([$json,$dsl,$sql] as $g) {
            self::assertEquals($expected,$g);
            self::assertSame($emitter->export($expected),$emitter->export($g));
            self::assertSame(GraphChecksumCalculator::calculate($expected),GraphChecksumCalculator::calculate($g));
        }
        self::assertSame([5,20,90,70],array_keys($sql->nodesById));
        self::assertSame([305,101],array_map(fn($edge)=>$edge->id,$sql->edgesFrom[20]));
        self::assertSame(['en','es'],array_keys($sql->metadataByNode[20]));
        self::assertSame(['en','es'],array_keys($sql->labelsByEdge[305]));
        self::assertSame(['context_value','custom_rule'],array_map(fn($c)=>$c->rule,$sql->conditionsByEdge[101]));
        self::assertSame('1.0.0',$sql->conditionsByEdge[101][0]->version);
        self::assertSame(3.0,$sql->metadataByNode[20]['en']->extras['typed'][0]);
        self::assertSame(3.0,$sql->labelsByEdge[305]['en']->extras['count']);
        self::assertSame(['mixed','content'],array_map(fn($o)=>$o->type,$sql->outputsByNode[90]));
        self::assertNull($sql->outputsByNode[90][0]->label);
        self::assertSame([],$sql->outputsByNode[70]);
        self::assertSame(10,$pdo->selectCount);
        self::assertFalse($pdo->inTransaction());
    }

    public function testGraphLocalIdentifiersCannotLeakBetweenGraphs(): void
    {
        $pdo=self::pdo();
        SqlGraphFixture::createSchema($pdo);
        $a=SqlGraphFixture::richPayload();
        $b=$a;
        $b['graph_id']=43;
        $b['graph_code']='second';
        $b['metadata'][0]['title']='Second graph';
        $b['labels'][0]['text']='Second label';
        $b['conditions'][0]['params']['value']=21;
        $b['outputs'][0]['url']='https://example.test/other';
        $b['webhooks'][0]['secret']='other-test';
        SqlGraphFixture::insertPayload($pdo,$a);
        SqlGraphFixture::insertPayload($pdo,$b);
        $repo=new SqlGraphRepository($pdo);
        foreach ([$a,$b] as $p) {
            $g=(new SqlGraphLoader($repo,allowedCustomHandlers:['audit_handler']))->load($p['graph_code']);
            self::assertEquals((new ArrayGraphLoader($p,allowedCustomHandlers:['audit_handler']))->load($p['graph_code']),$g);
        }
        self::assertSame(20,$pdo->selectCount);
    }

    public function testBulkQueryCountDoesNotGrowWithGraphSize(): void
    {
        $pdo=self::pdo();
        SqlGraphFixture::createSchema($pdo);
        foreach ([2,1000] as $size) {
            $p=['graph_id'=>$size,'graph_code'=>'size-'.$size,'root_node_id'=>1,'nodes'=>[],'edges'=>[]];
            for ($i=1;$i<=$size;++$i) {
                $p['nodes'][]=['id'=>$i,'is_terminal'=>$i===$size];
                if ($i<$size) {
                    $p['edges'][]=['id'=>$i*10,'from'=>$i,'to'=>$i+1];
                    $p['labels'][]=['edge_id'=>$i*10,'lang'=>'es','text'=>'Continuar'];
                }
            }
            SqlGraphFixture::insertPayload($pdo,$p);
            $pdo->selectCount=0;
            $g=self::load($pdo,$p['graph_code']);
            self::assertCount($size,$g->nodesById);
            self::assertCount($size-1,$g->edgesById);
            self::assertSame(10,$pdo->selectCount);
        }
    }

    public function testRepositoryReadsConsistentSqliteSnapshotDuringConcurrentWrite(): void
    {
        $path=tempnam(sys_get_temp_dir(),'graph-snapshot-');
        $reader=null;
        $writer=null;
        try {
            $reader=self::pdo('sqlite:'.$path);
            $reader->exec('PRAGMA journal_mode=WAL');
            SqlGraphFixture::createSchema($reader);
            SqlGraphFixture::insertPayload($reader,SqlGraphFixture::richPayload());
            $writer=new PDO('sqlite:'.$path,options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $writes=0;
            $reader->beforeSelect=static function (string $query) use ($writer,&$writes): void {
                if (str_contains($query,'FROM graph_nodes') && $writes===0) {
                    ++$writes;
                    $writer->beginTransaction();
                    $writer->exec("UPDATE graphs SET graph_version='1.2.4' WHERE id=42");
                    $writer->exec("UPDATE graph_node_metadata SET title='New revision' WHERE graph_id=42 AND id=907");
                    $writer->exec("UPDATE graph_edge_labels SET text='New label' WHERE graph_id=42 AND edge_id=305 AND lang='en'");
                    $writer->commit();
                }
            };
            $first=self::load($reader,'repo-roundtrip');
            self::assertSame(1,$writes);
            self::assertSame('1.2.3',$first->graphVersion);
            self::assertSame('Start',$first->metadataByNode[20]['en']->title);
            self::assertSame('Finish',$first->labelsByEdge[305]['en']->text);
            self::assertFalse($reader->inTransaction());
            $reader->beforeSelect=null;
            $second=self::load($reader,'repo-roundtrip');
            self::assertSame('1.2.4',$second->graphVersion);
            self::assertSame('New revision',$second->metadataByNode[20]['en']->title);
            self::assertSame('New label',$second->labelsByEdge[305]['en']->text);
        } finally {
            $reader=null;
            $writer=null;
            foreach ([$path,$path.'-wal',$path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testCallerTransactionIsNeverCommittedOrRolledBackByRepository(): void
    {
        $pdo=self::pdo();
        SqlGraphFixture::createSchema($pdo);
        SqlGraphFixture::insertPayload($pdo,SqlGraphFixture::richPayload());
        $pdo->beginTransaction();
        try {
            self::load($pdo,'repo-roundtrip');
            self::fail('Expected transaction ownership rejection.');
        } catch (LoaderInvalidArrayException $e) {
            self::assertSame('graph_snapshot_requires_own_transaction',$e->context['reason']);
            self::assertTrue($pdo->inTransaction());
        } finally {
            $pdo->rollBack();
        }
        self::assertSame('repo-roundtrip',self::load($pdo,'repo-roundtrip')->graphCode);
    }

    public static function corruptRows(): iterable
    {
        yield 'orphan node webhook'=>["UPDATE graph_node_webhooks SET node_id=999 WHERE graph_id=42"];
        yield 'orphan edge webhook'=>["UPDATE graph_edge_webhooks SET edge_id=999 WHERE graph_id=42"];
        yield 'invalid extras'=>["UPDATE graph_edge_labels SET extras='invalid' WHERE graph_id=42"];
        yield 'invalid metadata extras'=>["UPDATE graph_node_metadata SET extras='false' WHERE graph_id=42"];
        yield 'invalid rule params'=>["UPDATE graph_edge_conditions SET params='null' WHERE graph_id=42"];
        yield 'invalid events'=>["UPDATE graph_webhooks SET events='[1]' WHERE graph_id=42"];
        yield 'invalid allowed languages'=>["UPDATE graphs SET allowed_langs='false' WHERE id=42"];
        yield 'dangling edge'=>["UPDATE graph_edges SET to_node_id=999 WHERE graph_id=42 AND id=305"];
        yield 'failed SQL query'=>['DROP TABLE graph_edge_conditions'];
    }

    #[DataProvider('corruptRows')]
    public function testCorruptionNeverReturnsPartialGraphOrLeavesTransactionOpen(string $sql): void
    {
        $pdo=self::pdo();
        SqlGraphFixture::createSchema($pdo);
        SqlGraphFixture::insertPayload($pdo,SqlGraphFixture::richPayload());
        $pdo->exec($sql);
        try {
            self::load($pdo,'repo-roundtrip');
            self::fail('Corrupt graph accepted.');
        } catch (ExecKernelException $e) {
            self::assertNotEmpty($e->ekCode);
            self::assertFalse($pdo->inTransaction());
        }
    }

    public function testLoaderConsumesRepositoryContractAndValidatesIt(): void
    {
        $p=SqlGraphFixture::richPayload();
        $repo=$this->createMock(GraphRepositoryInterface::class);
        $repo->expects(self::once())->method('fetch')->with('repo-roundtrip')->willReturn($p);
        $graph=(new SqlGraphLoader($repo,allowedCustomHandlers:['audit_handler']))->load('repo-roundtrip');
        self::assertEquals((new ArrayGraphLoader($p,allowedCustomHandlers:['audit_handler']))->load('repo-roundtrip'),$graph);

        $p['edges']=[];
        $broken=$this->createMock(GraphRepositoryInterface::class);
        $broken->expects(self::once())->method('fetch')->willReturn($p);
        $this->expectException(ExecKernelException::class);
        (new SqlGraphLoader($broken))->load('repo-roundtrip');
    }

    public function testSqlSnapshotRequiresExceptionMode(): void
    {
        $pdo=self::pdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
        try {
            (new SqlGraphRepository($pdo))->fetch('missing');
            self::fail('Expected exception-mode requirement.');
        } catch (LoaderInvalidArrayException $e) {
            self::assertSame('graph_repository_requires_pdo_exception_mode',$e->context['reason']);
            self::assertFalse($pdo->inTransaction());
        }
    }

    public function testNumericStringFallbackKeepsExactCodePriority(): void
    {
        $pdo=self::pdo();
        SqlGraphFixture::createSchema($pdo);
        $p=SqlGraphFixture::richPayload();
        SqlGraphFixture::insertPayload($pdo,$p);
        $loader=new SqlGraphLoader(new SqlGraphRepository($pdo),allowedCustomHandlers:['audit_handler']);
        self::assertSame('repo-roundtrip',$loader->load(42)->graphCode);
        $pdo->selectCount=0;
        self::assertSame('repo-roundtrip',$loader->load('42')->graphCode);
        self::assertSame(11,$pdo->selectCount);
        self::assertSame('repo-roundtrip',$loader->load('+42')->graphCode);
        $other=$p;
        $other['graph_id']=43;
        $other['graph_code']='42';
        SqlGraphFixture::insertPayload($pdo,$other);
        $pdo->selectCount=0;
        self::assertSame(43,$loader->load('42')->graphId);
        self::assertSame(10,$pdo->selectCount);
        self::assertSame(42,$loader->load(42)->graphId);
    }
}
