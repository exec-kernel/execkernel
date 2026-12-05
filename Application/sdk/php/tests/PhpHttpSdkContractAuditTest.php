<?php
declare(strict_types=1);

use ExecKernel\Client\{ExecKernelHttpClient,GuzzleTransport};
use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\Exceptions\{ExecKernelConnectionException,ExecKernelException,ExecKernelInvalidStateException,ExecKernelTimeoutException};
use ExecKernel\Utils\{RetryPolicy,SdkEventDispatcher};
use GuzzleHttp\Psr7\{HttpFactory,Response};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface,ResponseInterface};

final class PhpHttpSdkContractAuditTest extends TestCase
{
    private static function reply(string $id='s',int $node=0):array {
        return ['status'=>200,'body'=>['session_id'=>$id,'state'=>['current_node'=>$node,'context'=>['v'=>1.0],'history'=>['nodes'=>[$node],'edges'=>[]]],
            'payload'=>['type'=>'node','node_id'=>$node,'edges'=>[]]]];
    }
    private static function client(PhpHttpAuditTransport $t,?SdkEventDispatcher $events=null):ExecKernelHttpClient {
        return new ExecKernelHttpClient(new Config('https://example.test',retryPolicy:new RetryPolicy(2,0),correlationId:'corr'),$t,$events);
    }
    public static function mutations():iterable {
        yield 'start'=>[static fn($c)=>$c->start('demo')];
        yield 'navigate'=>[static fn($c)=>$c->navigate(new SessionStateDTO('s',0),0)];
        yield 'resume'=>[static fn($c)=>$c->resume('s')];
        yield 'delete'=>[static fn($c)=>$c->destroy('s')];
    }
    #[DataProvider('mutations')]
    public function testUncertainMutationNeverRetries(callable $op):void {
        $t=new PhpHttpAuditTransport([new RuntimeException('synthetic lost response after possible commit'),self::reply()]);
        try {$op(self::client($t));self::fail('Uncertain operation reported success');}
        catch(ExecKernelException $e){self::assertSame(1,count($t->calls));}
    }
    public function testExplicitReadRetriesOnlyTransportFailure():void {
        $t=new PhpHttpAuditTransport([new ExecKernelConnectionException('EK-SYS-002','network'),['status'=>200,'body'=>['currentNode'=>0,'nodeStatus'=>'active']]]);
        self::assertSame(0,self::client($t)->status('s')->currentNode);self::assertCount(2,$t->calls);
        $t=new PhpHttpAuditTransport([['status'=>503,'body'=>['error'=>['code'=>'EK-SYS-002','message'=>'remote']]],['status'=>200,'body'=>['currentNode'=>0]]]);
        try {self::client($t)->status('s');self::fail('remote error swallowed');}
        catch(ExecKernelException $e){self::assertSame('EK-SYS-002',$e->code());self::assertCount(1,$t->calls);}
    }
    public function testDeleteEncodingAndStrictConfirmation():void {
        $t=new PhpHttpAuditTransport([['status'=>200,'body'=>['deleted'=>'false']],['status'=>200,'body'=>['deleted'=>true]]]);
        $c=self::client($t);$id='s/a?b#c %';
        self::assertFalse($c->destroy($id));self::assertTrue($c->destroy($id));
        self::assertSame('/execkernel/session/'.rawurlencode($id),$t->calls[0][1]);
        self::assertSame([],$t->calls[0][2]);self::assertSame($id,$t->calls[0][3]['X-Session-Id']);
    }
    public static function malformed():iterable {
        yield 'wrong response identity'=>[static function(array &$r):void {$r['body']['session_id']='other';}];
        yield 'conflicting envelope identity'=>[static function(array &$r):void {$r['body']['state']['session_id']='other';}];
        yield 'conflicting envelope payload'=>[static function(array &$r):void {$r['body']['state']['payload']=['type'=>'terminal','node_id'=>0,'outputs'=>[]];}];
        yield 'malformed state wrapper'=>[static function(array &$r):void {$r['body']['state']='bad';$r['body']['node_id']=0;}];
        yield 'redirect status'=>[static function(array &$r):void {$r['status']=302;}];
        yield 'string status'=>[static function(array &$r):void {$r['status']='200';}];
        yield 'non-object body'=>[static function(array &$r):void {$r['body']='bad';}];
    }
    #[DataProvider('malformed')]
    public function testMalformedResponseDoesNotEmitSuccess(callable $change):void {
        $r=self::reply();$change($r);$t=new PhpHttpAuditTransport([$r]);
        $events=new SdkEventDispatcher();$ok=0;$errors=0;
        $events->on('session:node',static function()use(&$ok){++$ok;});
        $events->on('session:error',static function()use(&$errors){++$errors;});
        try {self::client($t,$events)->resume('s');self::fail('Malformed response accepted');}
        catch(ExecKernelException $e){self::assertSame(0,$ok);self::assertSame(1,$errors);self::assertCount(1,$t->calls);}
    }
    public function testActualStatusAndTraceCannotBeOverwrittenByBody():void {
        $t=new PhpHttpAuditTransport([['status'=>409,'headers'=>['X-Trace-Id'=>['actual-trace']],'body'=>['error'=>['code'=>'EK-CYCLE-001','message'=>'cycle',
            'details'=>['http'=>200,'trace_id'=>'wrong','extra'=>'x'],'context'=>['edge_id'=>0]]]]]);
        try {self::client($t)->navigate(new SessionStateDTO('s',0),0);self::fail('error accepted');}
        catch(ExecKernelException $e){
            self::assertSame('EK-CYCLE-001',$e->code());self::assertSame(409,$e->details()['http']);
            self::assertSame('actual-trace',$e->details()['trace_id']);self::assertSame(0,$e->details()['edge_id']);
            self::assertSame('x',$e->details()['extra']);self::assertCount(1,$t->calls);
        }
    }
    public function testLegacyFalseErrorFlagAndStrictStatusAndInspection():void {
        $r=self::reply();$r['body']['error']=false;
        $t=new PhpHttpAuditTransport([$r,['status'=>200,'body'=>['currentNode'=>'1.9']],['status'=>200,'body'=>['nodes'=>'bad','edges'=>[],'labels'=>[]]]]);
        $c=self::client($t);self::assertSame(0,$c->start('demo')->nodeId);
        foreach ([static fn()=>$c->status('s'),static fn()=>$c->inspect('demo')] as $call) {
            try {$call();self::fail('Invalid projection accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        }
    }
    public function testPsr18WirePreservesFloatAndHeaders():void {
        $p=new PhpHttpAuditPsrClient(new Response(200,['X-Trace-Id'=>'trace'],json_encode(self::reply()['body'],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)));
        $f=new HttpFactory();$g=new GuzzleTransport(new Config('https://example.test'),$p,$f,$f);
        $r=$g->request('POST','/execkernel/session/start',['flow'=>'demo','context'=>['v'=>1.0]],['Content-Type'=>'application/json']);
        self::assertSame(1.0,json_decode((string)$p->request->getBody(),true)['context']['v']);
        self::assertSame(1.0,$r['body']['state']['context']['v']);
        self::assertSame(['trace'],$r['headers']['x-trace-id']);
    }
    public static function invalidBodies():iterable {
        foreach (['','not json','null','[1,2]','{"session_id":"a","session_id":"b"}','{"context":{"v":1e400}}'] as $body) yield [$body];
    }
    #[DataProvider('invalidBodies')]
    public function testPsr18MalformedSuccessNeverBecomesEmptyArray(string $body):void {
        $f=new HttpFactory();$p=new PhpHttpAuditPsrClient(new Response(200,[],$body));$g=new GuzzleTransport(new Config('https://example.test'),$p,$f,$f);
        $this->expectException(ExecKernelException::class);
        $g->request('POST','/execkernel/session/start',['flow'=>'demo']);
    }
}
final class PhpHttpAuditTransport implements TransportInterface {
    public array $calls=[];
    public function __construct(private array $results){}
    public function request(string $method,string $uri,array $payload=[],array $headers=[]):array {
        $this->calls[]=[$method,$uri,$payload,$headers];$result=array_shift($this->results);
        if($result instanceof Throwable) throw $result;
        return $result??throw new RuntimeException('unexpected call');
    }
}
final class PhpHttpAuditPsrClient implements ClientInterface {
    public ?RequestInterface $request=null;
    public function __construct(private ResponseInterface $response){}
    public function sendRequest(RequestInterface $request):ResponseInterface {
        $this->request=$request;return $this->response;
    }
}
