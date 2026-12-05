<?php
declare(strict_types=1);

use ExecKernel\Application\Api\Middleware\{ExecKernelHttpMiddleware,HttpRequest,FlowHttpResponseFactory};
use ExecKernel\Client\{GuzzleTransport,ExecKernelHttpClient};
use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\Domain\Engine\{DebugPayloadBuilder,FixedTimeProvider,PayloadSanitizerInterface};
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Utils\SdkEventDispatcher;
use GuzzleHttp\Psr7\{HttpFactory,Response};
use PHPUnit\Framework\TestCase;

final class PayloadExposureAuditTest extends TestCase
{
    private const MARK='synthetic-private-exposure-fixture';
    private function loader():ArrayGraphLoader {
        return new ArrayGraphLoader(['graph_code'=>'exposure-audit','root_node_id'=>1,'default_lang'=>'es',
            'nodes'=>[['id'=>1],['id'=>2,'is_terminal'=>true]],'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'metadata'=>[['node_id'=>1,'lang'=>'es','title'=>'<fixture>','description'=>'text <fixture>']],
            'labels'=>[['edge_id'=>10,'lang'=>'es','text'=>'<choice>']],
            'conditions'=>[['edge_id'=>10,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>self::MARK]]]]);
    }
    private function engine(?DebugPayloadBuilder $debug=null):\ExecKernel\Domain\Engine\ExecKernel{
        return (new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000),debugPayloadBuilder:$debug);
    }
    public function testFactoryExposesTrustedPresentationSanitizer():void {
        $sanitizer=new class implements PayloadSanitizerInterface{
            public function title(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
            public function subtitle(?string $s):?string{return $s===null?null:$this->title($s);}
            public function description(?string $s):?string{return $this->subtitle($s);}
            public function labels(array $labels):array{
                foreach($labels as &$row){$row['text']=$this->title($row['text']);}
                return $labels;
            }
        };
        $g=$this->loader()->load('exposure-audit');
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000),payloadSanitizer:$sanitizer);
        $r=$engine->start($g,'es',new Context(['v'=>self::MARK]));
        self::assertSame('&lt;fixture&gt;',$r->payload['title']);
        self::assertSame('&lt;choice&gt;',$r->payload['edges'][0]['labels'][0]['text']);
        self::assertSame(10,$r->payload['edges'][0]['id']);
        self::assertTrue($r->payload['edges'][0]['enabled']);
    }
    public function testDefaultDebugDoesNotExposeConditionValues():void{
        $e=$this->engine(new DebugPayloadBuilder());
        $g=$this->loader()->load('exposure-audit');
        $r=$e->start($g,'es',new Context(['v'=>'different']),true);
        self::assertStringNotContainsString(self::MARK,json_encode($r->payload,JSON_THROW_ON_ERROR));
        self::assertSame('EK-RULE-003',$r->payload['debug']['edges'][0]['blocked']['ek_code']);
        self::assertSame('fail',$r->payload['debug']['edges'][0]['conditions'][0]['result']);
    }
    public function testInternalHttpErrorDoesNotExposeDependencyDetails():void{
        $r=(new FlowHttpResponseFactory($this->engine()))->error(
            new DependencyFailureException(['path'=>self::MARK,'message'=>self::MARK]),'trace-fixture');
        self::assertSame(500,$r->getStatus());
        self::assertSame('EK-SYS-002',$r->getBody()['error']['ek_code']);
        self::assertStringNotContainsString(self::MARK,$r->toJson());
        self::assertSame('trace-fixture',$r->getHeaders()['X-Trace-Id']);
    }
    public function testInvalidTraceCannotBeReflectedIntoResponseHeader():void{
        $middleware=new ExecKernelHttpMiddleware($this->engine(),$this->loader(),new InMemorySessionStore());
        foreach([['X-Trace-Id'=>"fixture\r\nX-Injected: yes"],['traceparent'=>'00-'.str_repeat('0',32).'-'.str_repeat('0',16).'-01']] as $headers){
            $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',[],headers:$headers));
            $trace=$r->getHeaders()['X-Trace-Id'];
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D',$trace);
            self::assertNotSame(str_repeat('0',32),$trace);
            self::assertSame($trace,$r->getBody()['error']['trace_id']);
        }
    }
    public function testPsrTransportEventsDoNotCarryCredentialsOrBody():void{
        $events=new SdkEventDispatcher();$observed=[];
        foreach(['http:request','http:response'] as $event)$events->on($event,function($p)use(&$observed){$observed[]=$p;});
        $p=new class implements \Psr\Http\Client\ClientInterface {
            public ?\Psr\Http\Message\RequestInterface $request=null;
            public function sendRequest(\Psr\Http\Message\RequestInterface $request):\Psr\Http\Message\ResponseInterface{
                $this->request=$request;
                return new Response(200,[],json_encode(['secret'=>'synthetic-private-exposure-fixture','deleted'=>true]));
            }
        };
        $f=new HttpFactory();
        $t=new GuzzleTransport(new Config('https://example.test'),$p,$f,$f,$events);
        $r=$t->request('DELETE','/execkernel/session/'.self::MARK,['secret'=>self::MARK],['Authorization'=>'Bearer '.self::MARK]);
        self::assertSame('Bearer '.self::MARK,$p->request->getHeaderLine('Authorization'));
        self::assertSame(self::MARK,$r['body']['secret']);
        self::assertStringNotContainsString(self::MARK,json_encode($observed,JSON_THROW_ON_ERROR));
        self::assertSame('/execkernel/session/{session_id}',$observed[0]['endpoint']);
        self::assertSame(200,$observed[1]['status']);
    }
    public function testSessionErrorEventIsNotFullFunctionalError():void{
        $events=new SdkEventDispatcher();$seen=[];
        $events->on('session:error',function($p)use(&$seen){$seen[]=$p;});
        $t=new class implements TransportInterface {
            public function request(string $method,string $uri,array $payload=[],array $headers=[]):array{
                return ['status'=>409,'headers'=>['X-Trace-Id'=>['trace-fixture']],'body'=>['error'=>[
                    'ek_code'=>'EK-STATE-007','message'=>'synthetic-private-exposure-fixture',
                    'context'=>['secret'=>'synthetic-private-exposure-fixture']]]];
            }
        };
        $c=new ExecKernelHttpClient(new Config('https://example.test'),$t,dispatcher:$events);
        try{$c->start('demo',['v'=>self::MARK]);self::fail('Expected rejection');}
        catch(\ExecKernel\Exceptions\ExecKernelException $e){
            self::assertSame(self::MARK,$e->getMessage());
            self::assertSame(self::MARK,$e->context()['secret']);
        }
        self::assertCount(1,$seen);
        self::assertStringNotContainsString(self::MARK,json_encode($seen,JSON_THROW_ON_ERROR));
        self::assertSame('EK-STATE-007',$seen[0]['error']['code']);
        self::assertSame(409,$seen[0]['error']['context']['http']);
        self::assertSame('trace-fixture',$seen[0]['error']['context']['trace_id']);
    }
    public function testConfigDoesNotDumpOrSerializeToken():void{
        $c=new Config('https://example.test',self::MARK);
        ob_start();var_dump($c);$dump=ob_get_clean();
        self::assertStringNotContainsString(self::MARK,$dump);
        self::assertSame(self::MARK,$c->authToken());
        $this->expectException(LogicException::class);serialize($c);
    }

    public function testBlockedMiddlewareResponseKeepsMachineContextNotRuleOperands():void{
        $store=new InMemorySessionStore();
        $e=$this->engine();
        $middleware=new ExecKernelHttpMiddleware($e,$this->loader(),$store);
        $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',[
            'flow'=>'exposure-audit','session_id'=>'fixture','context'=>['v'=>'different'],'lang'=>'es','timestamp'=>1700000000]));
        self::assertSame(200,$r->getStatus());
        $before=$store->load('fixture')->toArray();
        $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/next',[
            'session_id'=>'fixture','edge_id'=>10,'timestamp'=>1700000000]));
        self::assertGreaterThanOrEqual(400,$r->getStatus());
        self::assertSame('EK-SEC-NAV-002',$r->getBody()['error']['ek_code']);
        self::assertSame(10,$r->getBody()['error']['context']['edge_id']);
        self::assertStringNotContainsString(self::MARK,$r->toJson());
        self::assertSame($before,$store->load('fixture')->toArray());
    }

    public function testTrustedDebugContextRequiresExplicitOptionAndDoesNotChangeState():void{
        $g=$this->loader()->load('exposure-audit');
        $state=$this->engine()->start($g,'es',new Context(['v'=>'different']))->state;
        $before=$state->toArray();
        $e=$this->engine(new DebugPayloadBuilder(includeContext:true));
        $p=$e->getPayload($g,$state,'es',true);
        self::assertStringContainsString(self::MARK,json_encode($p,JSON_THROW_ON_ERROR));
        self::assertSame($before,$state->toArray());
        self::assertArrayNotHasKey('debug',$e->getPayload($g,$state,'es'));
    }

    public function testValidTraceparentRetainsCorrelationAndInvalidDirectResponseIsNormalized():void{
        $id='1234567890abcdef1234567890abcdef';
        $m=new ExecKernelHttpMiddleware($this->engine(),$this->loader(),new InMemorySessionStore());
        $r=$m->handle(new HttpRequest('POST','/execkernel/session/start',[],headers:[
            'traceparent'=>'00-'.$id.'-1234567890abcdef-01','X-Trace-Id'=>'legacy-fixture']));
        self::assertSame($id,$r->getHeaders()['X-Trace-Id']);
        self::assertSame($id,$r->getBody()['trace_id']);
        $r=new \ExecKernel\Application\Api\Middleware\HttpResponse(400,['trace_id'=>"bad\nheader",'error'=>['trace_id'=>'bad']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D',$r->getHeaders()['X-Trace-Id']);
        self::assertSame($r->getBody()['trace_id'],$r->getBody()['error']['trace_id']);
    }

}
