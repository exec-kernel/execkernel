<?php

declare(strict_types=1);

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\SessionIntegrityException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionGraphIdentityAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function graph(string $code, ?int $id = null): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>$code, 'graph_id'=>$id, 'root_node_id'=>20,
            'graph_version'=>'1.2.3','dsl_version'=>'1.0',
            'nodes'=>[['id'=>20,'is_terminal'=>false],['id'=>90,'is_terminal'=>true]],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
            'conditions'=>[['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
        ]))->load($code);
    }

    private static function engine(): ExecKernel
    {
        return (new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(self::NOW));
    }

    public function testDslWithoutNumericIdentityExecutesAndRestores(): void
    {
        $graph = (new DslGraphLoader())->load('flow no-id { nodes { node 20 root {} node 90 terminal {} } edges { edge 407:20->90 {} } }');
        self::assertNull($graph->graphId);
        $engine = self::engine();
        $start = $engine->start($graph,'es');
        self::assertSame('no-id',$start->state->graphCode);
        self::assertNull($start->state->flowId);
        $end = $engine->choose($graph,$start->state,407,'es');
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame([407],$end->state->history->edges());
        $state = SessionState::fromArray($end->state->toArray());
        self::assertSame('no-id',$state->graphCode);
        self::assertNull($state->flowId);
        self::assertSame($end->state->toArray(),$engine->resume($graph,$state,'es')->state->toArray());
    }

    public function testIdentityIsCanonicalEvenWithSameNumericIdAndTopology(): void
    {
        $a = self::graph('original',42);
        $b = self::graph('another',42);
        $engine = self::engine();
        $state = $engine->start($a,'es',new Context(['age'=>21]))->state;
        $before = $state->toArray();
        $events = [];
        foreach (['engine.choose','engine.transitioned','navigation.start','runtime.session_resumed','payload.build'] as $name) {
            $engine->on($name,static function () use (&$events,$name):void {$events[]=$name;});
        }
        $dispatcher = new FlowEventsDispatcher();
        $evaluator = new ConditionEvaluator([], $dispatcher, FixedTimeProvider::fromTimestamp(self::NOW));
        $navigator = new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher);
        $calls = [
            fn()=> $engine->choose($b,$state,407,'es'),
            fn()=> $engine->resume($b,$state,'es'),
            fn()=> $engine->getPayload($b,$state,'es'),
            fn()=> $navigator->navigate($b,$state,407),
            fn()=> $evaluator->evaluateEdge($b,$b->edgesById[407],$state),
            fn()=> (new PayloadBuilder())->build($b,$state,'es'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Cross-graph session accepted.');
            } catch (InvalidSessionStateException $e) {
                self::assertSame('EK-SESSION-002',$e->ekCode);
                self::assertSame('session_graph_code_mismatch',$e->context['reason']);
                self::assertSame($before,$state->toArray());
            }
        }
        self::assertSame([],$events);
    }

    public function testNumericReferenceIsNotTheGraphIdentity(): void
    {
        $a = self::graph('same-code',42);
        $b = self::graph('same-code',43);
        $engine = self::engine();
        $state = $engine->start($a,'es',new Context(['age'=>21]))->state;
        $end = $engine->choose($b,$state,407,'es');
        self::assertSame('same-code',$end->state->graphCode);
        self::assertSame(90,$end->state->currentNodeId);
        self::assertSame([407],$end->state->history->edges());
    }

    public static function missingCodes(): iterable
    {
        yield 'absent'=>[null,true];
        yield 'null'=>[null,false];
        yield 'empty'=>['',false];
        yield 'whitespace'=>['   ',false];
        yield 'numeric'=>[42,false];
    }

    #[DataProvider('missingCodes')]
    public function testRestoreRejectsAbsentOrInvalidGraphCodeEvenIfNumericIdExists(mixed $value,bool $remove): void
    {
        $state = self::engine()->start(self::graph('original',42),'es')->state;
        $data = $state->toArray();
        if ($remove) {unset($data['graph_code']);} else {$data['graph_code']=$value;}
        $this->expectException(InvalidSessionStateException::class);
        SessionState::fromArray($data);
    }

    public function testPersistenceCannotOverrideGraphCode(): void
    {
        $state = self::engine()->start(self::graph('original'),'es')->state;
        $serializer = new SessionStatePersistenceSerializer();
        self::assertSame('original',$serializer->serialize($state)['graph_code']);
        self::assertSame($state->toArray(),$serializer->deserialize($serializer->serialize($state))->toArray());
        $this->expectException(InvalidSessionStateException::class);
        $serializer->serialize($state,graphCode:'other');
    }

    public function testSessionSignatureCoversCanonicalIdentity(): void
    {
        $state = self::engine()->start(self::graph('original'),'es')->state;
        $signer = new HmacSessionIntegritySigner('test-only');
        $signature = $signer->sign($state);
        $data = $state->toArray();
        self::assertSame($data,SessionState::fromArray($data,integrity:$signer,signature:$signature)->toArray());
        $data['graph_code']='another';
        $this->expectException(SessionIntegrityException::class);
        SessionState::fromArray($data,integrity:$signer,signature:$signature);
    }

    public function testLocalSdkPersistsAndRestoresGraphWithoutNumericId(): void
    {
        $dir = sys_get_temp_dir().'/ek-session-code-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        $file=$dir.'/graph.flowdsl';
        $sessions=$dir.'/sessions';
        try {
            file_put_contents($file,'flow graph { nodes { node 20 root {} node 90 terminal {} } edges { edge 407:20->90 {} } }');
            $loader=new LocalGraphLoader(basePath:$dir);
            $adapter=new ExecKernelLocalAdapter(self::engine(),$loader,new FilesystemSessionStore($sessions),fn()=> 'identity-test');
            $start=$adapter->start('graph',[],'es');
            self::assertSame('graph',$start['graph_code']);
            self::assertNull($start['flow_id']);
            $next=$adapter->next($start,407);
            self::assertSame('terminal',$next['payload']['type']);
            $restored=$adapter->restore('identity-test','es');
            self::assertSame('graph',$restored['graph_code']);
            self::assertSame([407],$restored['history']['edges']);
            self::assertSame('terminal',$adapter->status('identity-test')['nodeStatus']);
        } finally {
            foreach (glob($sessions.'/*')?:[] as $path) {unlink($path);}
            if (is_dir($sessions)) {rmdir($sessions);}
            if (is_file($file)) {unlink($file);}
            rmdir($dir);
        }
    }

    public function testCodeOnlyGraphUsesRulesAndRejectsInvalidEdgeWithoutNumericCorrelation(): void
    {
        $graph = self::graph('rules-without-id');
        $engine = self::engine();
        $state = $engine->start($graph,'es',new Context(['age'=>16]))->state;
        foreach ([999=>'EK-SEC-NAV-001',407=>'EK-SEC-NAV-002'] as $edge=>$code) {
            try {
                $engine->choose($graph,$state,$edge,'es');
                self::fail('Expected rejection.');
            } catch (\ExecKernel\Exception\ExecKernelException $e) {
                self::assertSame($code,$e->ekCode);
                self::assertSame('rules-without-id',$state->graphCode);
                self::assertSame([],$state->history->edges());
            }
        }
        $adult = $engine->start($graph,'es',new Context(['age'=>21]))->state;
        self::assertSame('terminal',$engine->choose($graph,$adult,407,'es')->payload['type']);
    }

    public function testSignedRuntimeSessionEventIsRestorableWithIdentityAndVersions(): void
    {
        $graph = self::graph('signed-code');
        $signer = new HmacSessionIntegritySigner('test-only');
        $engine = (new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::NOW),sessionIntegrity:$signer,
        );
        $serialized = [];
        $engine->on('session.serialized',static function (array $event) use (&$serialized):void {
            $serialized[]=$event['payload']['session'] ?? $event['session'] ?? null;
        });
        $start = $engine->start($graph,'es',new Context(['age'=>21]));
        self::assertNotEmpty($serialized);
        $data = $serialized[0];
        self::assertIsArray($data);
        self::assertSame('signed-code',$data['graph_code']);
        self::assertSame('1.2.3',$data['graph_version']);
        self::assertSame($start->state->toArray(),SessionState::fromArray($data,integrity:$signer)->toArray());
    }
}
