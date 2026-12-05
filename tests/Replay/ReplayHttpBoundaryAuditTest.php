<?php

declare(strict_types=1);

namespace ExecKernel\Tests\Replay;

use ExecKernel\Application\Api\Middleware\HttpRequest;
use ExecKernel\Application\Api\Middleware\ReplayHttpMiddleware;
use ExecKernel\Application\Api\Middleware\ReplayRequestValidator;
use ExecKernel\Application\Api\Replay\GraphCodeResolverInterface;
use ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Replay\ReplayEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplayHttpBoundaryAuditTest extends TestCase
{
    private function fixture(): array
    {
        $trace=['version'=>'1.0','graph_code'=>'source','flow_id'=>101,'graph_version'=>'1.0.0','dsl_version'=>'1.0',
            'engine_version'=>'1.0.0','session'=>['session_id'=>'fixture','initial_min_state'=>['node_id'=>-3,'context'=>['v'=>1.0],'timestamp'=>100],
            'steps'=>[['step_number'=>0,'node_before'=>-3,'node_after'=>9,'selected_edge'=>0,'available_edges'=>[0],
                'context_diff'=>[],'evaluated_conditions'=>[],'timestamp'=>101]],
            'final'=>['node_id'=>9,'context'=>['v'=>1.0],'timestamp'=>101,'outputs'=>[]]]];
        $store=new class($trace) implements ReplaySessionStoreInterface {
            public bool $drop=false;
            public bool $mutate=false;
            public bool $throw=false;
            public mixed $stateGraphVersion=['invalid'];
            public ?array $report=null;
            public int $reads=0;
            public function __construct(public array $trace){}
            public function loadDebugReplayTrace(string $id):?array{++$this->reads;return $this->trace;}
            public function loadStateExport(string $id):?array{return ['session_id'=>'fixture','graph_code'=>'source',
                'graph_version'=>$this->stateGraphVersion,'context'=>['values'=>['v'=>1.0]],'history'=>['visited_nodes'=>[-3,9],'used_edges'=>[0]],
                'time_snapshot'=>['mode'=>'fixed','timestamp'=>100]];}
            public function saveComparisonReport(string $id,array $report):void{
                if($this->throw)throw new \RuntimeException('private-store-secret');
                if(!$this->drop)$this->report=$report;
                if($this->mutate && $this->report!==null)$this->report['final_context']['v']=1;
            }
            public function loadComparisonReport(string $id):?array{return $this->report;}
        };
        $loader=new class implements GraphLoaderInterface {
            public array $calls=[];
            public ?string $wrong=null;
            public ?int $wrongId=null;
            public function load(string|int $code):Graph {
                $this->calls[]=$code;
                return new Graph($this->wrong??(string)$code,[new Node(-3),new Node(9,true)],-3,
                    $this->wrongId??($code==='target'?202:101),edgesFrom:[-3=>[new Edge(0,-3,9)]],
                    graphVersion:'2.0.0',dslVersion:'1.0');
            }
        };
        $resolver=new class implements GraphCodeResolverInterface {
            public array $calls=[];
            public function resolveGraphCode(int $id):string{$this->calls[]=$id;return $id===202?'target':'source';}
        };
        $d=new FlowEventsDispatcher();
        $engine=new ReplayEngine(new Navigator(new ConditionEvaluator([],$d,\ExecKernel\Domain\Engine\FixedTimeProvider::fromTimestamp(100)),new CycleBreaker($d),$d));
        $live=(new ExecKernelFactory())->build();
        return [new ReplayHttpMiddleware($engine,$store,$loader,$live,$resolver),$store,$loader,$resolver,$live];
    }

    public function testFetchRejectsWrongSessionReturnedByStore():void {
        [$api,$store,$loader]=$this->fixture();
        $store->trace['session']['session_id']='other';
        $r=$api->handle(new HttpRequest('GET','/api/replay/fixture'));
        self::assertNotSame(200,$r->getStatus());self::assertArrayNotHasKey('replay',$r->getBody());self::assertSame([],$loader->calls);
    }

    public function testExplicitLegacySelectorResolvesBeforeHistoricalDefault():void {
        [$api,$store,$loader,$resolver]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','flow_id'=>202]));
        self::assertSame(200,$r->getStatus());self::assertSame([202],$resolver->calls);
        self::assertSame(['target'],$loader->calls);self::assertSame('target',$r->getBody()['target_graph_code']);
        self::assertSame('source',$r->getBody()['source_graph_code']);
    }

    public function testLoaderCannotSubstituteGraphCode():void {
        [$api,$store,$loader]=$this->fixture();$loader->wrong='wrong';
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target']));
        self::assertNotSame(200,$r->getStatus());self::assertNull($store->report);
    }

    public function testRequestedRevisionIsEnforcedInBothModes():void {
        [$api,$store,$loader]=$this->fixture();
        foreach(['strict','reeval'] as $mode){
            $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>$mode,'graph_version'=>'bogus']));
            self::assertNotSame(200,$r->getStatus(),$mode);
        }
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['graph_version'=>'1.0.0']));
        self::assertSame(200,$r->getStatus());
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>'reeval','graph_version'=>'2.0.0']));
        self::assertSame(200,$r->getStatus());
    }

    public function testRequestedDslRevisionIsEnforced():void {
        [$api]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>'reeval','dsl_version'=>'bad']));
        self::assertNotSame(200,$r->getStatus());
    }

    public function testConflictingPathIdentityIsRejectedBeforeLookup():void {
        [$api,$store]=$this->fixture();
        foreach(['GET','POST'] as $method){
            $path=$method==='GET'?'/api/replay/fixture':'/api/replay/session/fixture';
            $r=$api->handle(new HttpRequest($method,$path,['session_id'=>'other']));
            self::assertNotSame(200,$r->getStatus());
        }
        self::assertSame(0,$store->reads);
    }

    public static function badSelectors():array {
        return [
            'overflow step'=>[['step'=>(string)PHP_INT_MAX.'0']],
            'overflow range'=>[['range'=>'0-'.PHP_INT_MAX.'0']],
            'negative step'=>[['step'=>-1]],
            'both selectors'=>[['step'=>0,'range'=>'0-0']],
        ];
    }

    #[DataProvider('badSelectors')]
    public function testInvalidExportSelectorFailsValidation(array $payload):void {
        $this->expectException(MalformedRequestException::class);
        (new ReplayRequestValidator())->validateExport(['session_id'=>'fixture']+$payload);
    }

    public function testOverflowLegacyAliasRejectedBeforeResolution():void {
        $this->expectException(MalformedRequestException::class);
        (new ReplayRequestValidator())->validateExecution(['session_id'=>'fixture','flow_id'=>(string)PHP_INT_MAX.'0'],'compare',null);
    }

    public function testReportReadbackRequiredAndExactTypesPreserved():void {
        foreach(['drop','mutate','throw'] as $fault){
            [$api,$store]=$this->fixture();$store->$fault=true;
            $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target']));
            self::assertSame(500,$r->getStatus(),$fault);
            self::assertFalse($r->getBody()['error']['context']['report_write_confirmed']);
            self::assertStringNotContainsString('private-store-secret',$r->toJson());
        }
        [$api,$store]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target']));
        self::assertSame(200,$r->getStatus());
        self::assertTrue($r->getBody()['report_write_confirmed']??false);
        self::assertSame(1.0,$store->report['final_context']['v']);
        self::assertSame($r->getBody()['source_hash'],$store->report['source_hash']);
        self::assertSame($r->getBody()['report_id'],$store->report['report_id']);
        foreach(['evidence_level','terminal_verified','final_timestamp','reconstructed_history'] as $key)
            self::assertSame($r->getBody()[$key],$store->report[$key]);
        $old=$store->report;
        $store->drop=true;
        $again=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target']));
        self::assertSame(500,$again->getStatus());
        self::assertSame($old,$store->report);
    }

    public function testUntrustedErrorContextNotEchoed():void {
        [$api]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>'private-secret-marker']));
        self::assertSame(400,$r->getStatus());self::assertStringNotContainsString('private-secret-marker',$r->toJson());
    }

    public function testMalformedSessionTypeAndMixedSourcesAreClientErrors():void {
        [$api,$store]=$this->fixture();
        foreach([
            new HttpRequest('POST','/api/replay/compare',['session_id'=>['invalid']]),
            new HttpRequest('POST','/api/replay/partial',['session_id'=>12]),
            new HttpRequest('GET','/api/replay/fixture',['step'=>0],['range'=>'0-0']),
            new HttpRequest('POST','/api/replay/session/fixture',[],['graph_version'=>'2.0.0']),
            new HttpRequest('POST','/api/replay/session/fixture',['source_kind'=>null]),
            new HttpRequest('POST','/api/replay/session/fixture',['overrides'=>['context'=>[0=>1,'valid'=>2]]]),
        ] as $request){
            $r=$api->handle($request);self::assertSame(400,$r->getStatus());self::assertStringNotContainsString('private-store-secret',$r->toJson());
        }
        self::assertSame(0,$store->reads);
    }

    public function testRouteSpecificSelectorsCannotBeSilentlyIgnored():void {
        [$api,$store]=$this->fixture();
        foreach([
            new HttpRequest('GET','/api/replay/fixture',[],['start_step'=>0]),
            new HttpRequest('GET','/api/replay/fixture',[],['replay_mode'=>'reeval']),
            new HttpRequest('POST','/api/replay/session/fixture',['start_step'=>0,'end_step'=>0]),
            new HttpRequest('POST','/api/replay/session/fixture',['step'=>0]),
            new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','range'=>'0-0']),
            new HttpRequest('POST','/api/replay/partial',['session_id'=>'fixture','mode'=>'reeval','start_step'=>0,'end_step'=>0]),
        ] as $request) {
            self::assertSame(400,$api->handle($request)->getStatus());
        }
        self::assertSame(0,$store->reads);
    }

    public function testExplicitCodeWinsAndResolvedAliasCannotChangeIdentity():void {
        [$api,$store,$loader,$resolver]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target','flow_id'=>101]));
        self::assertSame(200,$r->getStatus());self::assertSame([],$resolver->calls);
        self::assertSame('target',$store->report['graph_code']);self::assertSame(202,$store->report['flow_id']);
        self::assertSame(101,$store->report['source_flow_id']);
        $loader->wrongId=101;
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','flow_id'=>202]));
        self::assertNotSame(200,$r->getStatus());
        self::assertSame(202,$store->report['flow_id']);
    }

    public function testErrorsAndStrictDoNotDispatchLiveObservers():void {
        [$api,$store,$loader,$resolver,$live]=$this->fixture();
        $events=0;
        foreach(['runtime.error_detected','runtime.fatal_error','engine.error'] as $event)
            $live->on($event,function()use(&$events){++$events;});
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>'bad']));
        self::assertSame(400,$r->getStatus());self::assertSame(0,$events);
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['allow_webhooks'=>true]));
        self::assertSame(400,$r->getStatus());self::assertSame(0,$events);
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture'));
        self::assertSame(200,$r->getStatus());self::assertSame(0,$events);self::assertSame([],$loader->calls);
    }

    public function testStrictUnknownIdentityIsNotVerifiedByRequestLabel():void {
        [$api,$store]=$this->fixture();unset($store->trace['graph_version']);
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture',['graph_version'=>'1.0.0']));
        self::assertSame(400,$r->getStatus());
        $r=$api->handle(new HttpRequest('POST','/api/replay/session/fixture'));
        self::assertSame(200,$r->getStatus());self::assertNull($r->getBody()['source_graph_version']);
    }

    public function testInvalidStateScenarioProvenanceRejected():void {
        [$api,$store]=$this->fixture();
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target','source_kind'=>'state_export_scenario']));
        self::assertNotSame(200,$r->getStatus());
        $store->stateGraphVersion='1.0.0';
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',['session_id'=>'fixture','graph_code'=>'target','source_kind'=>'state_export_scenario']));
        self::assertSame(200,$r->getStatus());self::assertSame('scenario_only',$r->getBody()['source_evidence_level']);
        self::assertFalse($r->getBody()['historical_comparison_complete']);
    }
}
