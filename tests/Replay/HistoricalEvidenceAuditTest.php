<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{ConditionEvaluator,CycleBreaker,FlowEventsDispatcher,Navigator,FixedTimeProvider};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Replay\{ReplayEngine,ReplayMode,ReplayRequest,ReplayStep,DebugReplayExporter,ReplayDivergence};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HistoricalEvidenceAuditTest extends TestCase
{
    private const T=1700000000;
    private function graph():Graph {
        return (new ArrayGraphLoader([
            'graph_code'=>'historical-audit','graph_id'=>0,'graph_version'=>'1.0.0','dsl_version'=>'1.0','schema_version'=>'1.0',
            'root_node_id'=>-3,'default_lang'=>'es','nodes'=>[['id'=>-3],['id'=>0],['id'=>9,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-3,'to'=>0],['id'=>-7,'from'=>0,'to'=>9]],
            'conditions'=>[['edge_id'=>-7,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1.0]],
                ['edge_id'=>-7,'rule'=>'context_value','params'=>['key'=>'w','operator'=>'==','value'=>true]],
                ['edge_id'=>-7,'rule'=>'visited_node','params'=>['node_id'=>-3]]],
        ]))->load('historical-audit');
    }
    private static function outcome(string $rule='context_value',mixed $result=true,int $edge=-7):array{
        return ['edge_id'=>$edge,'rule'=>$rule,'result'=>$result];
    }
    private static function first():ReplayStep{return new ReplayStep(0,-3,0,0,[0],['v'=>1.0,'nullable'=>null],self::T+1,[]);}
    private static function second():ReplayStep{return new ReplayStep(1,0,9,-7,[-7],['w'=>true],self::T+2,[self::outcome(),self::outcome(),self::outcome('visited_node')]);}
    private function engine():ReplayEngine{
        $d=new FlowEventsDispatcher();
        return new ReplayEngine(new Navigator(new ConditionEvaluator([],$d,FixedTimeProvider::fromTimestamp(self::T)),new CycleBreaker($d),$d));
    }
    private function request(array $steps,?Graph $graph=null,string $code='historical-audit'):ReplayRequest{
        return new ReplayRequest(ReplayMode::STRICT,-3,['v'=>1,'keep'=>'x'],self::T,$steps,$graph,$code,0,'1.0.0');
    }
    public static function badSteps():iterable{
        $a=self::first();$b=self::second();$rows=$b->evaluatedConditions;
        foreach([
            'duplicate ordinal'=>[new ReplayStep(0,0,9,-7,[-7],[],self::T+2,$rows)],
            'gap'=>[new ReplayStep(2,0,9,-7,[-7],[],self::T+2,$rows)],
            'backwards time'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T,$rows)],
            'missing time'=>[new ReplayStep(1,0,9,-7,[-7],[],null,$rows)],
            'missing edge'=>[new ReplayStep(1,0,9,null,[-7],[],self::T+2,$rows)],
            'missing availability'=>[new ReplayStep(1,0,9,-7,null,[],self::T+2,$rows)],
            'duplicate availability'=>[new ReplayStep(1,0,9,-7,[-7,-7],[],self::T+2,$rows)],
            'availability wrong origin'=>[new ReplayStep(1,0,9,-7,[-7,0],[],self::T+2,$rows)],
            'missing outcomes'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,null)],
            'missing repeated occurrence'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[self::outcome(),self::outcome('visited_node')])],
            'false selected outcome'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[self::outcome(result:false),self::outcome(),self::outcome('visited_node')])],
            'wrong rule sequence'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[self::outcome('visited_node'),self::outcome(),self::outcome()])],
            'extra occurrence'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[...$rows,self::outcome()])],
            'nonboolean outcome'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[self::outcome(result:1),self::outcome(),self::outcome('visited_node')])],
            'unknown outcome edge'=>[new ReplayStep(1,0,9,-7,[-7],[],self::T+2,[...$rows,self::outcome(edge:0)])],
        ] as $name=>$steps)yield $name=>[[$a,...$steps]];
        yield 'wrong origin'=>[[new ReplayStep(0,-3,9,-7,[-7],[],self::T+1,$rows)]];
        yield 'nonzero first step'=>[[new ReplayStep(4,-3,0,0,[0],[],self::T+1,[]),new ReplayStep(5,0,9,-7,[-7],[],self::T+2,$rows)]];
    }
    #[DataProvider('badSteps')]
    public function testStrictRejectsIncoherentHistory(array $steps):void{
        $this->expectException(ReplayMissingSessionDataException::class);
        $this->engine()->replay($this->request($steps,$this->graph()));
    }
    public function testStrictChecksGraphIdentity():void{
        $this->expectException(ReplayMissingSessionDataException::class);
        $this->engine()->replay($this->request([self::first(),self::second()],$this->graph(),'other'));
    }
    public function testGraphlessStrictStillRequiresRecordedOutcomesAndBooleanResults():void{
        foreach([
            new ReplayStep(0,-3,0,0,[0],[],self::T+1),
            new ReplayStep(0,-3,0,0,[0],[],self::T+1,[self::outcome(result:false,edge:0)]),
            new ReplayStep(0,-3,0,0,[0],[],self::T+1,[['edge_id'=>0,'rule'=>'context_value','result'=>'true']]),
        ] as $step){
            try{$this->engine()->replay($this->request([$step]));self::fail('Invalid graphless trace accepted');}
            catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        }
    }
    public function testValidTraceReconstructsTypedContextAndDoesNotEvaluateRules():void{
        $steps=[self::first(),self::second()];
        $result=$this->engine()->replay($this->request($steps,$this->graph()));
        self::assertSame(9,$result->finalNodeId);self::assertSame(['v'=>1.0,'keep'=>'x','nullable'=>null,'w'=>true],$result->finalContext);
        self::assertSame($steps,$result->steps);self::assertFalse($result->divergenceReport->hasDivergences());
    }
    public function testDtoDoesNotRetainExternalReferences():void{
        $v=1.0;$edge=0;$outcome=true;
        $s=new ReplayStep(0,-3,0,0,[&$edge],['v'=>&$v],self::T+1,[['edge_id'=>0,'rule'=>'context_value','result'=>&$outcome]]);
        $steps=[&$s];$r=new ReplayRequest(ReplayMode::STRICT,-3,['v'=>&$v],self::T,$steps);
        $div=new ReplayDivergence(0,'fixture',['v'=>&$v],['v'=>&$v],['v'=>&$v]);
        $original=$s;$s=self::first();$v=7;$edge=9;$outcome=false;
        self::assertSame($original,$r->steps[0]);self::assertSame(1.0,$r->initialContext['v']);
        self::assertSame([0],$original->availableEdges);self::assertSame(1.0,$original->contextDiff['v']);
        self::assertTrue($original->evaluatedConditions[0]['result']);
        self::assertSame(['v'=>1.0],$div->expected);self::assertSame(['v'=>1.0],$div->actual);self::assertSame(['v'=>1.0],$div->details);
    }
    private function payload():array{
        return ['version'=>'1.0','engine_version'=>'engine-legacy-1','graph_code'=>'historical-audit','flow_id'=>0,'graph_version'=>'2025-01-01',
            'session'=>['session_id'=>'fixture','graph_code'=>'historical-audit','flow_id'=>0,
                'initial_min_state'=>['node_id'=>-3,'context'=>['v'=>1.0],'timestamp'=>self::T],
                'steps'=>[
                    ['step_number'=>0,'node_before'=>-3,'node_after'=>0,'selected_edge'=>0,'available_edges'=>[0],'context_diff'=>['v'=>1.0],'timestamp'=>self::T+1,'evaluated_conditions'=>[]],
                    ['step_number'=>1,'node_before'=>0,'node_after'=>9,'selected_edge'=>-7,'available_edges'=>[-7],'context_diff'=>['w'=>true],'timestamp'=>self::T+2,'evaluated_conditions'=>[self::outcome(),self::outcome(),self::outcome('visited_node')]],
                ],'final'=>['node_id'=>9,'context'=>['v'=>1.0,'w'=>true],'outputs'=>[]]]];
    }
    public static function badExport():iterable {
        foreach(['relative-clock','overflow-clock','invalid-calendar','fractional-clock','graph-conflict','flow-conflict','flow-overflow',
            'missing-diff','missing-outcomes','malformed-ordinal','final-node','final-context','reordered','nondeclarative','unknown-version'] as $case)yield [$case];
    }
    #[DataProvider('badExport')]
    public function testExporterRejectsInvalidHistoricalEvidence(string $case):void{
        $p=$this->payload();$s=&$p['session'];$a=&$s['steps'][0];
        switch($case){
            case 'relative-clock':$a['timestamp']='tomorrow';break;
            case 'overflow-clock':$a['timestamp']='999999999999999999999999';break;
            case 'invalid-calendar':$a['timestamp']='2025-02-30T00:00:00Z';break;
            case 'fractional-clock':$a['timestamp']='2023-11-14T22:13:21.5Z';break;
            case 'graph-conflict':$s['graph_code']='other';break;
            case 'flow-conflict':$s['flow_id']=1;break;
            case 'flow-overflow':$s['flow_id']=$p['flow_id']='999999999999999999999';break;
            case 'missing-diff':unset($a['context_diff']);break;
            case 'missing-outcomes':unset($a['evaluated_conditions']);break;
            case 'malformed-ordinal':$a['step_number']='0';break;
            case 'final-node':$s['final']['node_id']=0;break;
            case 'final-context':$s['final']['context']['v']=1;break;
            case 'reordered':unset($a);$s['steps']=array_reverse($s['steps']);break;
            case 'nondeclarative':$a['context_diff']['bad']=new stdClass();break;
            case 'unknown-version':$p['version']='2.0';break;
        }
        $rejected=false;
        try{(new DebugReplayExporter())->export($p);}
        catch(InvalidArgumentException|ReplayMissingSessionDataException){$rejected=true;}
        self::assertTrue($rejected,'Invalid export accepted: '.$case);
    }
    public function testExportPreservesFloatAndAbsoluteTime():void{
        $p=$this->payload();
        $p['session']['initial_min_state']['timestamp']='2023-11-14T23:13:20+01:00';
        $p['session']['steps'][0]['timestamp']='2023-11-14T22:13:21Z';
        $export=json_decode((new DebugReplayExporter())->exportAsJson($p),true,512,JSON_THROW_ON_ERROR);
        self::assertSame(self::T,$export['session']['initial_min_state']['timestamp']);
        self::assertSame(self::T+1,$export['session']['steps'][0]['timestamp']);
        self::assertSame(1.0,$export['session']['initial_min_state']['context']['v']);
        self::assertSame(1.0,$export['session']['final']['context']['v']);
        self::assertSame('2025-01-01',$export['graph_version']);
    }

    public function testStrictReconstructsRecordedPastWithoutClockOrStopwatch():void{
        $clock=new class implements \ExecKernel\Domain\Engine\TimeProvider{
            public function now():DateTimeImmutable{throw new LogicException('Historical replay consulted runtime clock');}
        };
        $watch=new class implements \ExecKernel\Domain\Engine\StopwatchInterface{
            public function start():\ExecKernel\Domain\Engine\StopwatchRunningInterface{throw new LogicException('Historical replay executed runtime');}
        };
        $d=new FlowEventsDispatcher();$calls=0;
        $d->on('engine.transitioned',function()use(&$calls){++$calls;});
        $e=new ReplayEngine(new Navigator(new ConditionEvaluator([],$d,$clock,stopwatch:$watch),new CycleBreaker($d),$d,$watch));
        // Replaying recorded truth is not testing today's condition values.
        $steps=[self::first(),new ReplayStep(1,0,9,-7,[-7],['w'=>false],self::T+2,self::second()->evaluatedConditions)];
        $context=['v'=>1.0,'keep'=>'x','nullable'=>null,'w'=>false];
        $final=['node_id'=>9,'context'=>$context,'timestamp'=>self::T+2,'is_terminal'=>true,
            'outputs'=>[['type'=>'redirect','url'=>'https://example.invalid/historical']]];
        $r=$e->replay(new ReplayRequest(ReplayMode::STRICT,-3,['v'=>1,'keep'=>'x'],self::T,$steps,$this->graph(),
            'historical-audit',0,'engine-older',graphVersion:'1.0.0',dslVersion:'1.0',recordedFinal:$final));
        self::assertSame('graph_consistency',$r->evidenceLevel);
        self::assertTrue($r->terminalVerified);self::assertSame(self::T+2,$r->finalTimestamp);
        self::assertSame(['nodes'=>[-3,0,9],'edges'=>[0,-7]],$r->reconstructedHistory);
        self::assertSame($context,$r->finalContext);self::assertSame($final,$r->recordedFinal);
        self::assertSame(0,$calls);
    }

    public function testGraphlessAndExplicitNonterminalEvidenceAreNotTerminalCertification():void{
        $e=$this->engine();
        $r=$e->replay($this->request([self::first(),self::second()]));
        self::assertSame('trace_consistency',$r->evidenceLevel);self::assertNull($r->terminalVerified);
        $r=$e->replay(new ReplayRequest(ReplayMode::STRICT,-3,['v'=>1],self::T,[self::first()],$this->graph(),
            expectedTerminal:false));
        self::assertSame(0,$r->finalNodeId);self::assertFalse($r->terminalVerified);
        self::assertSame(['nodes'=>[-3,0],'edges'=>[0]],$r->reconstructedHistory);
        $r=$e->replay(new ReplayRequest(ReplayMode::STRICT,9,[],self::T,[],$this->graph()));
        self::assertTrue($r->terminalVerified);self::assertSame(['nodes'=>[9],'edges'=>[]],$r->reconstructedHistory);
    }

    public function testDeclaredGraphAndDslRevisionMustMatchSuppliedGraph():void{
        foreach([['graphVersion'=>'other'],['dslVersion'=>'other']] as $version){
            $request=new ReplayRequest(ReplayMode::STRICT,-3,['v'=>1],self::T,[self::first(),self::second()],$this->graph(),...$version);
            try{$this->engine()->replay($request);self::fail('Wrong historical revision accepted');}
            catch(ReplayMissingSessionDataException $e){self::assertSame('historical_graph_mismatch',$e->context['reason']);}
        }
    }

    public function testExporterValidatesWholeSourceAndLabelsInspectionWindow():void{
        $e=new DebugReplayExporter();$p=$this->payload();
        $full=$e->export($p);
        self::assertSame('full_trace',$full['export_scope']);
        self::assertSame($full,$e->export($full));
        $window=$e->export($p,step:1);
        self::assertSame('inspection_window',$window['export_scope']);
        self::assertSame(['start_step'=>1,'end_step'=>1,'source_step_count'=>2],$window['window']);
        self::assertSame(-3,$window['session']['initial_min_state']['node_id']);
        self::assertSame(0,$window['session']['steps'][0]['node_before']);
        $bad=$p;$bad['session']['steps'][0]['timestamp']='tomorrow';
        $forged=$window;$forged['export_scope']='full_trace';
        foreach([
            fn()=> $e->export($window),fn()=> $e->export($forged),fn()=> $e->export($bad,step:1),
            fn()=> $e->export($p,step:1,rangeStart:0),fn()=> $e->export($p,step:-1),
            fn()=> $e->export($p,rangeStart:0,rangeEnd:2),
        ] as $call){
            try{$call();self::fail('Invalid evidence window accepted');}
            catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        }
    }

    public function testStrictAdapterDoesNotSortOrCoerceStoredEvidence():void{
        $p=$this->payload();
        $store=new class($p) implements \ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface{
            public function __construct(public array $trace){}
            public function loadDebugReplayTrace(string $sessionId):?array{return $this->trace;}
            public function loadStateExport(string $sessionId):?array{throw new LogicException('wrong source');}
            public function saveComparisonReport(string $sessionId,array $report):void{throw new LogicException('strict wrote report');}
            public function loadComparisonReport(string $sessionId):?array{return null;}
        };
        $loader=new class implements \ExecKernel\Domain\Graph\GraphLoaderInterface{
            public function load(string|int $graphCode):Graph{throw new LogicException('strict loaded current graph');}
        };
        $api=new \ExecKernel\Application\Api\Middleware\ReplayHttpMiddleware($this->engine(),$store,$loader,
            (new \ExecKernel\Infrastructure\Engine\ExecKernelFactory())->build());
        $call=fn(array $body=[])=>$api->handle(new \ExecKernel\Application\Api\Middleware\HttpRequest('POST','/api/replay/session/fixture',['replay_mode'=>'strict']+$body));
        $r=$call();self::assertSame(200,$r->getStatus());self::assertSame('trace_consistency',$r->getBody()['evidence_level']);
        self::assertNull($r->getBody()['terminal_verified']);self::assertSame(['nodes'=>[-3,0,9],'edges'=>[0,-7]],$r->getBody()['reconstructed_history']);
        $store->trace['session']['steps']=array_reverse($p['session']['steps']);
        self::assertNotSame(200,$call()->getStatus());
        $store->trace=$p;$store->trace['session']['session_id']='other';
        self::assertNotSame(200,$call()->getStatus());
        $store->trace=$p;
        self::assertNotSame(200,$call(['overrides'=>['context'=>['v'=>0]]])->getStatus());
        self::assertNotSame(200,$call(['graph_code'=>'other'])->getStatus());
        self::assertSame($p,$store->trace);
    }

    public function testNonDeclarativeEvidenceAndCyclicReferencesAreRejected():void{
        $cycle=[];$cycle['self']=&$cycle;
        foreach([['v'=>INF],['v'=>"\xff"],['v'=>new stdClass()],$cycle,[0=>'not-map']] as $bad){
            try{new ReplayRequest(ReplayMode::STRICT,-3,$bad,self::T,[]);self::fail('Invalid data accepted');}
            catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        }
    }

}
