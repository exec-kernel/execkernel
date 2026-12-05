<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphLoadingFinalAuditTest extends TestCase
{
    private static function payload(string $code = 'real', int $id = 42): array
    {
        return [
            'graph_code' => $code, 'graph_id' => $id, 'root_node_id' => 20,
            'nodes' => [['id'=>20,'is_terminal'=>false],['id'=>90,'is_terminal'=>true]],
            'edges' => [['id'=>407,'from'=>20,'to'=>90]],
        ];
    }

    public static function formats(): iterable
    {
        yield 'JSON' => ['json'];
        yield 'FlowDSL' => ['flowdsl'];
    }

    #[DataProvider('formats')]
    public function testNamedLocalLookupCannotReturnAnotherGraphOrEmitSuccess(string $extension): void
    {
        $dir = sys_get_temp_dir().'/ek-final-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        $path = $dir.'/requested.'.$extension;
        $p = self::payload();
        $dispatcher = new FlowEventsDispatcher();
        $events = [];
        $dispatcher->on('graph.load.complete', static function (array $event) use (&$events): void { $events[] = $event; });
        try {
            $contents = $extension === 'json' ? json_encode($p,JSON_THROW_ON_ERROR)
                : (new FlowDslExporter())->export((new ArrayGraphLoader($p))->load('real'));
            file_put_contents($path,$contents);
            $loader = new LocalGraphLoader(basePath:$dir,dispatcher:$dispatcher);
            try {
                $loader->load('requested');
                self::fail('Wrong identity accepted.');
            } catch (ExecKernelException $e) {
                self::assertSame('graph_identity_mismatch',$e->context['reason']);
            }
            self::assertSame([],$events);
            // An explicit path still means import this file, whatever its name.
            self::assertSame('real',$loader->load($path)->graphCode);
            self::assertCount(1,$events);
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function testNumericLocalLookupDoesNotConfuseCodeWithAdapterId(): void
    {
        $dir = sys_get_temp_dir().'/ek-final-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        $paths = [$dir.'/42.json',$dir.'/real.json',$dir.'/duplicate.json'];
        try {
            file_put_contents($paths[0],json_encode(self::payload('42',43),JSON_THROW_ON_ERROR));
            file_put_contents($paths[1],json_encode(self::payload(),JSON_THROW_ON_ERROR));
            $loader = new LocalGraphLoader(basePath:$dir);
            self::assertSame(42,$loader->load(42)->graphId);
            self::assertSame('real',$loader->load(42)->graphCode);
            self::assertSame(43,$loader->load('42')->graphId);
            file_put_contents($paths[2],json_encode(self::payload('duplicate',42),JSON_THROW_ON_ERROR));
            try {
                $loader->load(42);
                self::fail('Ambiguous numeric identity accepted.');
            } catch (ExecKernelException $e) {
                self::assertSame('ambiguous_graph_id',$e->context['reason']);
            }
        } finally {
            foreach ($paths as $path) {
                if (is_file($path)) { unlink($path); }
            }
            rmdir($dir);
        }
    }

    public function testNamedLocalLookupSupportsDotsInCanonicalCode(): void
    {
        $dir = sys_get_temp_dir().'/ek-final-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        $path = $dir.'/real.v1.json';
        try {
            file_put_contents($path,json_encode(self::payload('real.v1'),JSON_THROW_ON_ERROR));
            self::assertSame('real.v1',(new LocalGraphLoader(basePath:$dir))->load('real.v1')->graphCode);
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function testNamedMemoryLookupDoesNotConfuseCodeAndNumericId(): void
    {
        $loader = new LocalGraphLoader(graphRepository:['42'=>self::payload('real',42)]);
        $this->expectException(ExecKernelException::class);
        $loader->load('42');
    }

    public static function invalidRows(): iterable
    {
        foreach (['nodes','edges','labels','metadata','outputs','conditions'] as $collection) {
            yield $collection => [$collection];
        }
    }

    #[DataProvider('invalidRows')]
    public function testRawPipelineRejectsScalarRowsAsGraphErrors(string $collection): void
    {
        $p = self::payload();
        $p[$collection][] = 123;
        $raw = new RawGraphData(
            graphCode:$p['graph_code'],rootNodeId:$p['root_node_id'],
            nodes:$p['nodes'],edges:$p['edges'],labels:$p['labels']??[],
            metadata:$p['metadata']??[],outputs:$p['outputs']??[],conditions:$p['conditions']??[],
        );
        $this->expectException(GraphValidationException::class);
        GraphValidationPipeline::default(engineVersion:'1.0.0',strict:false)->validate($raw);
    }

    public function testDirectGraphCannotContainForbiddenSelfLoopWithTerminalExit(): void
    {
        try {
            new Graph('direct',[new Node(20),new Node(90,true)],20,
                edgesFrom:[20=>[new Edge(407,20,20),new Edge(408,20,90)]]);
            self::fail('Direct Graph admitted a forbidden self-loop.');
        } catch (GraphValidationException $e) {
            self::assertSame('EK-GRAPH-031',$e->ekCode);
        }
    }
}
