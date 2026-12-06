<?php
declare(strict_types=1);

use ExecKernel\Application\Api\Middleware\{ErrorHttpMapper,ExecKernelHttpMiddleware,HttpRequest,HttpRequestNormalizer,FlowRequestValidator,FlowHttpResponseFactory,SdkApiCompatibilityValidator};
use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\{ExceptionFactory,ErrorCatalog,ExecKernelException,GenericExecKernelException,EdgeReuseException,DependencyFailureException,SerializationException,InvalidSessionStateException};
use ExecKernel\Exceptions\ExecKernelException as SdkException;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Serializer\PayloadHydrator;
use ExecKernel\SessionStore\{SessionStoreInterface,SessionPersistenceResult};
use ExecKernel\Utils\ExecKernelErrorMapper;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SharedErrorContractAuditTest extends TestCase
{
    public function testFactoryPreservesAllReceivedMetadataEvenForConcreteCode():void {
        $f=new ExceptionFactory();
        $wire=['error'=>['code'=>'EK-CYCLE-001','message'=>'Custom text','severity'=>'warning','hint'=>'No retry',
            'details'=>['edge_id'=>0,'extra'=>1.0],'context'=>['node_id'=>-2,'trace_id'=>'trace'],
            'http'=>409]];
        $e=$f->fromArray($wire);
        self::assertSame('EK-CYCLE-001',$e->ekCode);
        self::assertSame('Custom text',$e->getMessage());
        self::assertSame('WARNING',$e->severity);
        self::assertSame('No retry',$e->hint);
        self::assertSame(409,$e->httpStatus());
        self::assertSame(0,$e->context['edge_id']);
        self::assertSame(1.0,$e->context['extra']);
        self::assertSame(-2,$e->context['node_id']);
        self::assertSame('trace',$e->context['trace_id']);
        self::assertInstanceOf(EdgeReuseException::class,$f->fromCode('EK-CYCLE-001',['edge_id'=>0]));
    }

    public function testFactoryDoesNotCoerceOrDiscardContextAndCodes():void {
        $f=new ExceptionFactory();
        foreach (['1.9',1.9,'9e1',true] as $id) {
            $e=$f->fromCode('EK-CYCLE-001',['edge_id'=>$id]);
            self::assertInstanceOf(GenericExecKernelException::class,$e);
            self::assertSame($id,$e->context['edge_id']);
        }
        $e=$f->fromArray(['ek_code'=>'EK-CYCLE-001','code'=>'EK-API-003','context'=>['_message'=>'literal']]);
        self::assertSame('EK-SYS-001',$e->ekCode);
        self::assertSame('literal',$e->context['_message']);
        foreach (ErrorCatalog::get() as $code=>$def) {
            self::assertSame($code,$f->fromCode($code)->ekCode);
        }
    }

    public function testSdkMapperDistinguishesDomainAndTransportAndPreservesLegacyTrace():void {
        $mapper=new ExecKernelErrorMapper();
        $e=$mapper->fromThrowable(new InvalidSessionStateException(['reason'=>'corrupt']));
        self::assertSame('EK-SESSION-002',$e->code());
        self::assertSame('corrupt',$e->details()['reason']);
        self::assertSame('FATAL',$e->severity());
        $e=$mapper->fromThrowable(new RuntimeException('synthetic internal timeout'));
        self::assertSame('EK-SYS-001',$e->code());
        self::assertNotInstanceOf(ExecKernelConnectionException::class,$e);
        $dto=(new PayloadHydrator())->hydrateError(['error'=>['ek_code'=>'EK-API-003','message'=>'Denied','http'=>401,
            'details'=>['a'=>1],'context'=>['b'=>2]],'trace_id'=>'legacy-trace']);
        $e=$mapper->fromErrorDto($dto);
        self::assertSame('EK-API-003',$e->code());
        self::assertNotInstanceOf(ExecKernelConnectionException::class,$e);
        self::assertSame(401,$e->details()['http']);
        self::assertSame('legacy-trace',$e->details()['trace_id']);
        self::assertSame(1,$e->details()['a']);self::assertSame(2,$e->details()['b']);
    }

    public function testNeutralSdkExecutionClassAndCanonicalStateCodes():void {
        $mapper=new ExecKernelErrorMapper();
        self::assertFalse(class_exists('ExecKernel\\Exceptions\\ExecKernelRemoteErrorException'));
        $cases=[
            [new \ExecKernel\Exception\FlowNotFoundException('missing'), 'EK-API-004', 404, \ExecKernel\Exceptions\ExecKernelExecutionException::class],
            [new \ExecKernel\Exception\SessionNotFoundException('missing'), 'EK-SESSION-001', 404, \ExecKernel\Exceptions\ExecKernelInvalidStateException::class],
            [new \ExecKernel\Exception\InvalidEdgeException(99,1), 'EK-SEC-NAV-001', 400, \ExecKernel\Exceptions\ExecKernelInvalidStateException::class],
            [new \ExecKernel\Exception\CycleBreakerViolationException(5), 'EK-SEC-CYC-001', 409, \ExecKernel\Exceptions\ExecKernelInvalidStateException::class],
            [new \ExecKernel\Exception\ForbiddenEdgeException(9), 'EK-SEC-NAV-002', 403, \ExecKernel\Exceptions\ExecKernelExecutionException::class],
            [new \ExecKernel\Exception\SessionExpiredException(1,2,1), 'EK-TIME-002', 410, \ExecKernel\Exceptions\ExecKernelInvalidStateException::class],
        ];
        foreach ($cases as [$domain,$code,$status,$class]) {
            $local=$mapper->fromThrowable($domain);
            self::assertInstanceOf($class,$local);
            self::assertSame($code,$local->code());
            self::assertSame($status,(new ErrorHttpMapper())->resolveStatus($domain));
            $remote=$mapper->fromErrorDto((new PayloadHydrator())->hydrateError([
                'error'=>['code'=>$code,'message'=>'Public diagnostic','details'=>['http'=>$status,'trace_id'=>'trace-parity']]
            ]));
            self::assertInstanceOf($class,$remote);
            self::assertSame($code,$remote->code());
            self::assertSame(['http'=>$status,'trace_id'=>'trace-parity'],$remote->details());
        }
        $unexpected=$mapper->fromThrowable(new RuntimeException('synthetic private'));
        self::assertInstanceOf(\ExecKernel\Exceptions\ExecKernelExecutionException::class,$unexpected);
        self::assertSame('EK-SYS-001',$unexpected->code());
        self::assertSame('Unexpected SDK adapter error',$unexpected->getMessage());
    }

    public function testMiddlewareFaultsAre5xxAndTraceIsStable():void {
        $factory=new FlowHttpResponseFactory((new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0)));
        foreach ([new DependencyFailureException(['reason'=>'io']),new SerializationException(),new GenericExecKernelException('EK-SYS-001','bad',httpStatus:200)] as $e) {
            $r=$factory->error($e,'trace-test');
            self::assertSame(500,$r->getStatus());
            self::assertSame(500,$r->getBody()['error']['http']);
            self::assertSame($e->ekCode,$r->getBody()['error']['ek_code']);
            self::assertSame('trace-test',$r->getHeaders()['X-Trace-Id']);
            self::assertSame('trace-test',$r->getBody()['error']['trace_id']);
        }
        self::assertSame(500,(new ErrorHttpMapper())->resolveStatus(new GenericExecKernelException('EK-TEST-001','bad',httpStatus:200)));
    }

    public static function invalidRequest():iterable {
        foreach (['1.9',1.9,'1e2','1',true] as $edge) yield 'edge '.json_encode($edge)=>[['session_id'=>'s','edge_id'=>$edge]];
        foreach (['1.9',1.9,'1e2',true] as $ts) yield 'timestamp '.json_encode($ts)=>[['session_id'=>'s','edge_id'=>0,'timestamp'=>$ts]];
        yield 'null context'=>[['session_id'=>'s','edge_id'=>0,'context'=>null]];
    }
    #[DataProvider('invalidRequest')]
    public function testMiddlewareRejectsCoercion(array $payload):void {
        $this->expectException(\ExecKernel\Exception\RequestInputException::class);
        (new FlowRequestValidator())->validateNext($payload);
    }

    public function testMiddlewareRequestIdentityAndVersionDeclarations():void {
        $n=new HttpRequestNormalizer();
        self::assertSame('a/b?c',$n->normalize(new HttpRequest('DELETE','/execkernel/session/a%2Fb%3Fc'))['payload']['session_id']);
        foreach ([new HttpRequest('DELETE','/execkernel/session/a',['session_id'=>'b']),new HttpRequest('DELETE','/execkernel/session/a/b')] as $r) {
            try{$n->normalize($r);self::fail('Ambiguous path accepted');}catch(\ExecKernel\Exception\RequestInputException $e){self::assertSame('EK-INPUT-400',$e->ekCode);}
        }
        $v=new SdkApiCompatibilityValidator();
        foreach ([
            [new HttpRequest('POST','/execkernel/session/start'),['sdk_version'=>[]]],
            [new HttpRequest('POST','/execkernel/session/start',headers:['X-Api-Version'=>'v2']),['api_version'=>'v1','sdk_version'=>'1.0.0']],
            [new HttpRequest('POST','/execkernel/session/start'),['sdk_version'=>'bogus']],
        ] as [$r,$p]) {
            try{$v->validate($r,$p);self::fail('Malformed or conflicting declaration accepted');}catch(\ExecKernel\Exception\RequestInputException $e){self::assertSame('EK-INPUT-400',$e->ekCode);}
        }
    }

    public function testStatelessMiddlewareResponseCannotBeMistakenForCommittedSdkState():void {
        $store=new class implements SessionStoreInterface {
            public function save(string $id,SessionState $s):SessionPersistenceResult{return SessionPersistenceResult::stateless($s);}
            public function load(string $id):?SessionState{return null;}
            public function delete(string $id):void{}
        };
        $loader=new ArrayGraphLoader(['graph_code'=>'demo','root_node_id'=>0,'nodes'=>[['id'=>0],['id'=>1,'is_terminal'=>true]],'edges'=>[['id'=>0,'from'=>0,'to'=>1]]]);
        $middleware=new ExecKernelHttpMiddleware((new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0)),$loader,$store);
        $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',['flow'=>'demo','timestamp'=>0,'context'=>['n'=>1.0]]));
        self::assertSame(200,$r->getStatus());
        self::assertFalse($r->getBody()['persisted']);
        self::assertSame(1.0,json_decode($r->toJson(),true)['state']['context']['n']);
        $transport=new class($r) implements TransportInterface {
            public function __construct(private $r){}
            public function request(string $method,string $uri,array $payload=[],array $headers=[]):array{return ['status'=>$this->r->getStatus(),'body'=>$this->r->getBody(),'headers'=>$this->r->getHeaders()];}
        };
        try{(new ExecKernelHttpClient(new Config('https://example.test'),$transport))->start('demo');self::fail('Unconfirmed state accepted');}
        catch(SdkException $e){self::assertSame('EK-SYS-002',$e->code());}
    }

    public function testBundledMiddlewareSignedIdentityClockAndDeletePath():void {
        $graph=['graph_code'=>'signed-middleware','graph_id'=>0,'root_node_id'=>-2,
            'default_lang'=>'es','nodes'=>[['id'=>-2],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-2,'to'=>0]]];
        $store=new InMemorySessionStore();
        $middleware=new ExecKernelHttpMiddleware((new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0)),
            new ArrayGraphLoader($graph),$store);
        $sid='local/a?b';
        $start=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',['flow'=>0,'session_id'=>$sid,'context'=>['n'=>1.0]]));
        self::assertSame(200,$start->getStatus(),json_encode($start->getBody()));
        self::assertTrue($start->getBody()['persisted']);
        self::assertSame(0,$start->getBody()['state']['created_at']);
        self::assertSame(-2,$start->getBody()['state']['current_node']);
        $before=$store->load($sid)->toArray();
        $collision=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',['flow'=>0,'session_id'=>$sid]));
        self::assertSame('EK-SESSION-002',$collision->getBody()['error']['ek_code']);
        self::assertSame($before,$store->load($sid)->toArray());
        $next=$middleware->handle(new HttpRequest('POST','/execkernel/session/next',['session_id'=>$sid,'edge_id'=>0]));
        self::assertSame(200,$next->getStatus(),json_encode($next->getBody()));
        self::assertSame(0,$next->getBody()['state']['current_node']);
        self::assertSame(1.0,json_decode($next->toJson(),true)['state']['context']['n']);
        $wrong=$middleware->destroy(new HttpRequest('POST','/execkernel/session/start',['session_id'=>$sid]));
        self::assertSame(400,$wrong->getStatus());
        self::assertNotNull($store->load($sid));
        $path='/execkernel/session/'.rawurlencode($sid);
        $conflict=$middleware->destroy(new HttpRequest('DELETE',$path,['session_id'=>'different']));
        self::assertSame(400,$conflict->getStatus());
        self::assertNotNull($store->load($sid));
        foreach([1,2] as $_) {
            $deleted=$middleware->destroy(new HttpRequest('DELETE',$path));
            self::assertSame(200,$deleted->getStatus());
            self::assertSame($sid,$deleted->getBody()['session_id']);
            self::assertTrue($deleted->getBody()['deleted']);
        }
        self::assertNull($store->load($sid));
    }

}
