<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{ConditionEvaluator,CycleBreaker,FlowEventsDispatcher,Navigator,FixedTimeProvider,NullStopwatch};
use ExecKernel\Domain\Graph\{Graph,Node,Edge,Condition,GraphLoaderInterface};
use ExecKernel\Replay\{ReplayEngine,ReplayRequest,ReplayMode,ReplayStep,ReplayScenario};
use ExecKernel\Exception\{ReplayMissingSessionDataException,InvalidRuleFormatException};
use ExecKernel\Application\Api\Middleware\{ReplayHttpMiddleware,HttpRequest};
use ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use PHPUnit\Framework\TestCase;

final class ComparativeReplayAuditTest extends TestCase
{
    private const T=1700000000;
    private function graph(array $rules=[],string $variant='normal'):Graph{
        $edges=[-3=>[new Edge(0,-3,0)],0=>[new Edge(-7,0,9)]];
        if($variant==='removed')$edges[0]=[new Edge(8,0,9)];
        if($variant==='remap')$edges[0]=[new Edge(-7,0,8)];
        if($variant==='source')$edges=[-3=>[new Edge(0,-3,0),new Edge(-7,-3,9)],0=>[new Edge(8,0,9)]];
        $conditions=$rules===[]?[]:[-7=>$rules];
        $nodes=[new Node(-3),new Node(0),new Node($variant==='remap'?8:9,true)];
        return new Graph('compare-audit',$nodes,-3,0,
            edgesFrom:$edges,conditionsByEdge:$conditions,graphVersion:'1.2.0',dslVersion:'1.0',schemaVersion:'1.0');
    }
    private function engine():ReplayEngine{
        $d=new FlowEventsDispatcher();$w=new NullStopwatch();
        return new ReplayEngine(new Navigator(new ConditionEvaluator([],$d,FixedTimeProvider::fromTimestamp(self::T),stopwatch:$w),new CycleBreaker($d),$d,$w));
    }
    private function request(Graph $g,array $outcomes,?array $steps=null):ReplayRequest{
        return new ReplayRequest(ReplayMode::REEVALUATION,-3,['v'=>1,'w'=>true],self::T,$steps??[
            new ReplayStep(0,-3,0,0,[0],['v'=>1.0],self::T+5,[]),
            new ReplayStep(1,0,9,-7,[-7],[],self::T+10,$outcomes)
        ],$g,graphCode:'compare-audit',graphVersion:'1.2.0',dslVersion:'1.0');
    }
    private function outcome(string $rule,array $params,mixed $actual):array{
        return ['edge_id'=>-7,'rule'=>$rule,'result'=>true,'details'=>['input'=>$params,'actual'=>$actual,
            'reason'=>null,'ek_code'=>null,'context'=>[],'duration_ms'=>5.0]];
    }
    public function testRepeatedRuleOccurrenceCannotHideTypedDifference():void{
        $a=['key'=>'v','operator'=>'==','value'=>1.0];$b=['key'=>'w','operator'=>'==','value'=>true];
        $rows=[$this->outcome('context_value',$a,1),$this->outcome('context_value',$b,true)];
        $r=$this->engine()->replay($this->request($this->graph([new Condition('context_value',$a),new Condition('context_value',$b)]),$rows));
        self::assertSame(9,$r->finalNodeId);
        $d=$r->divergenceReport->divergences;
        self::assertCount(1,$d);self::assertSame('rule_outcome_mismatch',$d[0]->type);
        self::assertSame(0,$d[0]->details['occurrence']);self::assertSame(1,$d[0]->expected['details']['actual']);
        self::assertSame(1.0,$d[0]->actual['details']['actual']);
    }
    public function testRemovedAndRemappedEdgesBecomeDivergencesNotInputExceptions():void{
        foreach(['removed'=>'edge_missing','source'=>'edge_source_mismatch','remap'=>'node_after_mismatch'] as $variant=>$type){
            $r=$this->engine()->replay($this->request($this->graph(variant:$variant),[]));
            self::assertTrue($r->divergenceReport->hasDivergences());self::assertSame($type,$r->divergenceReport->divergences[0]->type);
            self::assertSame($variant==='remap'?8:0,$r->finalNodeId);
        }
    }
    public function testRuleOrderAndMultiplicityAreCompared():void{
        $a=['key'=>'v','operator'=>'==','value'=>1.0];
        $b=['node_id'=>-3];
        $r=$this->engine()->replay($this->request($this->graph([new Condition('visited_node',$b),new Condition('context_value',$a)]),
            [['edge_id'=>-7,'rule'=>'context_value','result'=>true],['edge_id'=>-7,'rule'=>'visited_node','result'=>true]]));
        self::assertContains('rule_order_mismatch',array_map(fn($d)=>$d->type,$r->divergenceReport->divergences));
        $r=$this->engine()->replay($this->request($this->graph([new Condition('context_value',$a)]),[
            ['edge_id'=>-7,'rule'=>'context_value','result'=>true],['edge_id'=>-7,'rule'=>'context_value','result'=>true]]));
        self::assertContains('rule_missing',array_map(fn($d)=>$d->type,$r->divergenceReport->divergences));
    }
    public function testMalformedTargetRuleIsNotAComparisonResult():void{
        $this->expectException(InvalidRuleFormatException::class);
        $this->engine()->replay($this->request($this->graph([new Condition('context_value',['key'=>'v','operator'=>'bogus'])]),[]));
    }
    private function trace():array{
        return ['version'=>'1.0','engine_version'=>'historical-engine','graph_code'=>'compare-audit','flow_id'=>0,
            'graph_version'=>'1.0.0','dsl_version'=>'1.0',
            'session'=>['session_id'=>'fixture','graph_code'=>'compare-audit','flow_id'=>0,
                'initial_min_state'=>['node_id'=>-3,'context'=>['v'=>1,'w'=>true],'timestamp'=>self::T],
                'steps'=>[
                    ['step_number'=>0,'node_before'=>-3,'node_after'=>0,'selected_edge'=>0,'available_edges'=>[0],
                        'context_diff'=>['v'=>1.0],'timestamp'=>self::T+5,'evaluated_conditions'=>[]],
                    ['step_number'=>1,'node_before'=>0,'node_after'=>9,'selected_edge'=>-7,'available_edges'=>[-7],
                        'context_diff'=>[],'timestamp'=>self::T+10,'evaluated_conditions'=>[
                            ['edge_id'=>-7,'rule'=>'context_value','result'=>true],
                            ['edge_id'=>-7,'rule'=>'visited_node','result'=>true],
                            ['edge_id'=>-7,'rule'=>'session_age','result'=>true]]],
                ],'final'=>['node_id'=>9,'context'=>['v'=>1.0,'w'=>true],'timestamp'=>self::T+10,'outputs'=>[]]]];
    }
    private function api():array{
        $g=$this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>1.0]),
            new Condition('visited_node',['node_id'=>-3]),new Condition('session_age',['min'=>10,'max'=>10])]);
        $store=new class($this->trace()) implements ReplaySessionStoreInterface{
            public array $reports=[];
            public function __construct(public ?array $trace){}
            public function loadDebugReplayTrace(string $sessionId):?array{return $this->trace;}
            public function loadStateExport(string $sessionId):?array{return ['session_id'=>'fixture','graph_code'=>'compare-audit','flow_id'=>0,
                'time_snapshot'=>['mode'=>'fixed','timestamp'=>1700000000],'context'=>['values'=>['v'=>5,'w'=>false]],
                'history'=>['visited_nodes'=>[-3,0,9],'used_edges'=>[0,-7]]];}
            public function saveComparisonReport(string $sessionId,array $report):void{$this->reports[]=$report;}
            public function loadComparisonReport(string $sessionId):?array{return $this->reports[array_key_last($this->reports)]??null;}
        };
        $loader=new class($g) implements GraphLoaderInterface{
            public function __construct(private Graph $graph){}
            public function load(string|int $graphCode):Graph{return $this->graph;}
        };
        return [new ReplayHttpMiddleware($this->engine(),$store,$loader,(new ExecKernelFactory())->build()),$store];
    }
    public function testHistoricalPartialAndForkUseRealPrefixAndKeepSource():void{
        [$api,$store]=$this->api();$original=$store->trace;
        $request=['session_id'=>'fixture','replay_mode'=>'reeval','start_step'=>1,'end_step'=>1,'graph_code'=>'compare-audit'];
        $r=$api->handle(new HttpRequest('POST','/api/replay/partial',$request));
        self::assertSame(200,$r->getStatus());$body=$r->getBody();
        self::assertSame(9,$body['final_node_id']);self::assertSame(1.0,$body['final_context']['v']);
        self::assertSame(['nodes'=>[-3,0,9],'edges'=>[0,-7]],$body['reconstructed_history']);
        self::assertSame('debug_trace',$body['source_kind']);self::assertSame('1.0.0',$body['source_graph_version']);
        self::assertSame('1.2.0',$body['target_graph_version']);self::assertSame(['start_step'=>1,'end_step'=>1],$body['window']);
        $fork=$api->handle(new HttpRequest('POST','/api/replay/partial',$request+['overrides'=>['context'=>['v'=>2.0]]]));
        self::assertSame(200,$fork->getStatus());self::assertSame(0,$fork->getBody()['final_node_id']);
        self::assertSame(2.0,$fork->getBody()['final_context']['v']);self::assertSame($original,$store->trace);
    }
    public function testStrictWindowRejectsEndBeyondSourceAndRetainsPrefix():void{
        [$api]=$this->api();
        $base=['session_id'=>'fixture','replay_mode'=>'strict','start_step'=>1];
        $r=$api->handle(new HttpRequest('POST','/api/replay/partial',$base+['end_step'=>99]));
        self::assertNotSame(200,$r->getStatus());
        $r=$api->handle(new HttpRequest('POST','/api/replay/partial',$base+['end_step'=>1]));
        self::assertSame(200,$r->getStatus());self::assertSame(['nodes'=>[-3,0,9],'edges'=>[0,-7]],$r->getBody()['reconstructed_history']);
    }
    public function testMissingTraceDoesNotSilentlyUseFinalContextAsHistory():void{
        [$api,$store]=$this->api();$store->trace=null;
        $base=['session_id'=>'fixture','replay_mode'=>'reeval','graph_code'=>'compare-audit'];
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',$base));
        self::assertNotSame(200,$r->getStatus());self::assertSame([],$store->reports);
        $r=$api->handle(new HttpRequest('POST','/api/replay/compare',$base+['source_kind'=>'state_export_scenario']));
        self::assertSame(200,$r->getStatus());self::assertSame('state_export_scenario',$r->getBody()['source_kind']);
        self::assertFalse($r->getBody()['historical_comparison_complete']);
    }
    public function testFullAndPartialBoundariesAndSourceDigest():void{
        $trace=$this->trace();
        $full=ReplayScenario::fromTrace($trace,ReplayMode::STRICT);
        $part=ReplayScenario::fromTrace($trace,ReplayMode::STRICT,start:0,end:0);
        $last=ReplayScenario::fromTrace($trace,ReplayMode::STRICT,start:1,end:1);
        $engine=$this->engine();
        $a=$engine->replay($full);$b=$engine->replay($part);$c=$engine->replay($last);
        self::assertSame(0,$b->finalNodeId);self::assertSame(self::T+5,$b->finalTimestamp);
        self::assertSame(['nodes'=>[-3,0],'edges'=>[0]],$b->reconstructedHistory);
        self::assertArrayNotHasKey('outputs',$b->recordedFinal);
        self::assertSame($a->finalContext,$c->finalContext);self::assertSame($a->reconstructedHistory,$c->reconstructedHistory);
        self::assertSame($a->recordedFinal,$c->recordedFinal);
        self::assertSame($a->sourceMetadata['source_hash'],$b->sourceMetadata['source_hash']);
        self::assertSame($a->sourceMetadata['source_hash'],$c->sourceMetadata['source_hash']);
        self::assertSame('trace_consistency',$c->sourceMetadata['source_evidence_level']);
        self::assertSame(self::T,$last->createdAt);self::assertSame(self::T+5,$last->lastTransitionAt);
        $trace['session']['steps'][0]['timestamp']=self::T-1;
        $this->expectException(ReplayMissingSessionDataException::class);
        ReplayScenario::fromTrace($trace,ReplayMode::STRICT,start:1,end:1);
    }

    public function testHistoricalGraphCrossCheckDoesNotSubstituteTarget():void{
        $g=$this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>1.0]),
            new Condition('visited_node',['node_id'=>-3]),new Condition('session_age',['min'=>10,'max'=>10])]);
        $trace=$this->trace();$trace['graph_version']='1.2.0';
        $r=$this->engine()->replay(ReplayScenario::fromTrace($trace,ReplayMode::STRICT,historicalGraph:$g,start:1,end:1));
        self::assertTrue($r->terminalVerified);self::assertSame('graph_consistency',$r->sourceMetadata['source_evidence_level']);
        $trace['graph_version']='1.0.0';
        $this->expectException(ReplayMissingSessionDataException::class);
        ReplayScenario::fromTrace($trace,ReplayMode::REEVALUATION,$g,$g);
    }

    public function testForkBoundaryChangesAndRecordedUpdatesKeepTheirOrder():void{
        $trace=$this->trace();
        $g=$this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>1.0]),
            new Condition('visited_node',['node_id'=>-3]),new Condition('session_age',['min'=>10,'max'=>10])]);
        $original=$trace;
        $e=$this->engine();
        // Fork at the root: step 0's recorded update replaces the override.
        $root=$e->replay(ReplayScenario::fromTrace($trace,ReplayMode::REEVALUATION,$g,overrides:['v'=>5.0,'extra'=>'fork']));
        self::assertSame(9,$root->finalNodeId);self::assertSame(1.0,$root->finalContext['v']);
        self::assertSame('fork',$root->finalContext['extra']);self::assertTrue($root->historicalComparisonComplete);
        self::assertSame(2,$root->completedStepCount);self::assertSame(2,$root->attemptedStepCount);
        self::assertContains('final_context_mismatch',array_map(fn($d)=>$d->type,$root->divergenceReport->divergences));
        // Fork after step 0: the exact same override is not overwritten.
        $branch=$e->replay(ReplayScenario::fromTrace($trace,ReplayMode::REEVALUATION,$g,start:1,end:1,overrides:['v'=>1]));
        self::assertSame(0,$branch->finalNodeId);self::assertSame(1,$branch->finalContext['v']);
        self::assertSame('edge_blocked',$branch->stopReason);self::assertFalse($branch->historicalComparisonComplete);
        self::assertSame(1,$branch->attemptedStepCount);self::assertSame(0,$branch->completedStepCount);
        self::assertContains('rule_outcome_mismatch',array_map(fn($d)=>$d->type,$branch->divergenceReport->divergences));
        self::assertSame($original,$trace);
    }

    public function testOtherEdgeOutcomesAreNotPretendedToBeReevaluated():void{
        $trace=$this->trace();
        $trace['session']['steps'][1]['evaluated_conditions'][]=['edge_id'=>99,'rule'=>'context_value','result'=>false];
        $g=$this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>1.0]),
            new Condition('visited_node',['node_id'=>-3]),new Condition('session_age',['min'=>10,'max'=>10])]);
        $r=$this->engine()->replay(ReplayScenario::fromTrace($trace,ReplayMode::REEVALUATION,$g));
        self::assertSame(9,$r->finalNodeId);self::assertFalse($r->divergenceReport->hasDivergences());
        self::assertSame('selected_edges_and_boundary',$r->sourceMetadata['comparison_scope']);
        self::assertSame(1,$r->sourceMetadata['uncompared_alternative_outcomes']);
    }

    public function testZeroStepTraceKeepsRecordedFinalAndDoesNotInventWindow():void{
        $trace=$this->trace();
        $trace['session']['initial_min_state']=['node_id'=>9,'context'=>['v'=>1.0],'timestamp'=>self::T];
        $trace['session']['steps']=[];
        $trace['session']['final']=['node_id'=>9,'context'=>['v'=>1.0],'is_terminal'=>true,'outputs'=>[['type'=>'content','content'=>'recorded']]];
        $r=$this->engine()->replay(ReplayScenario::fromTrace($trace,ReplayMode::STRICT));
        self::assertSame($trace['session']['final']+['timestamp'=>self::T],$r->recordedFinal);
        self::assertSame(['start_step'=>0,'end_step'=>null],$r->sourceMetadata['window']);
        self::assertSame(['nodes'=>[9],'edges'=>[]],$r->reconstructedHistory);
    }

    public function testStateScenarioRejectsMissingFixedClockAndIntermediateWindow():void{
        $g=$this->graph();
        $state=['session_id'=>'fixture','context'=>['values'=>['v'=>1.0]],
            'history'=>['visited_nodes'=>[-3,0,9],'used_edges'=>[0,-7]],
            'time_snapshot'=>['mode'=>'fixed','timestamp'=>self::T]];
        $r=$this->engine()->replay(ReplayScenario::fromStateExport($state,$g));
        self::assertSame('state_export_scenario',$r->sourceMetadata['source_kind']);self::assertFalse($r->historicalComparisonComplete);
        self::assertSame('fixed_scenario',$r->timeBasis);self::assertSame(9,$r->finalNodeId);
        foreach([fn()=>ReplayScenario::fromStateExport($state,$g,1,1),
            fn()=>ReplayScenario::fromStateExport(array_replace($state,['time_snapshot'=>['timestamp'=>self::T]]),$g),
            fn()=>ReplayScenario::fromStateExport(array_replace($state,['history'=>['visited_nodes'=>[-3,0,9],'used_edges'=>['0',-7]]]),$g)] as $make){
            try{$make();self::fail('Incomplete state scenario accepted');}
            catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        }
    }

}
