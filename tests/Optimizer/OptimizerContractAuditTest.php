<?php
declare(strict_types=1);

use ExecKernel\Domain\Graph\{Condition,Edge,Graph,Node};
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Optimizer\{GraphScanner,OptimizerReport,OptimizerRunner,OptimizerRulePluginInterface,RulesInspector,Simulator};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OptimizerContractAuditTest extends TestCase {
    private static function graph(array $rules=[]): Graph {
        return new Graph(rootNodeId:0,graphCode:'optimizer-audit',nodesById:[new Node(0,false),new Node(-1,true),new Node(2,true)],
            edgesFrom:[0=>[new Edge(0,0,-1),new Edge(-3,0,2)]],
            conditionsByEdge:[0=>array_map(static fn($r)=>new Condition($r[0],$r[1]),$rules)]);
    }
    public static function impossible(): iterable {
        yield 'strict types'=>[[['context_value',['key'=>'k','operator'=>'==','value'=>1]],['context_value',['key'=>'k','op'=>'==','value'=>'1']]]];
        yield 'presence'=>[[['context_value',['key'=>'k','operator'=>'exists']],['context_value',['key'=>'k','operator'=>'not_exists']]]];
        yield 'numeric boundary'=>[[['context_value',['key'=>'k','operator'=>'>','value'=>10]],['context_value',['key'=>'k','operator'=>'<=','value'=>10]]]];
        yield 'membership'=>[[['context_value',['key'=>'k','operator'=>'in','value'=>[1,2]]],['context_value',['key'=>'k','operator'=>'not_in','value'=>[1,2]]]]];
        yield 'history'=>[[['visited_node',['node_id'=>-15,'expected'=>false]],['visited_node',['nodeId'=>-15,'must_be_visited'=>true]]]];
        yield 'clock'=>[[['time_window',['start_time'=>'22:00','end_time'=>'02:00']],['time_range',['start_time'=>'10:00','end_time'=>'11:00']]]];
        yield 'weekday'=>[[['weekday',['weekdays'=>['Monday']]],['time_window',['weekdays'=>['tuesday']]]]];
        yield 'age'=>[[['session_age',['min'=>10]],['time_window',['max_session_age'=>9]]]];
    }
    #[DataProvider('impossible')]
    public function testCanonicalContradiction(array $conditions): void {
        $graph=self::graph($conditions);
        $before=serialize($graph);
        $findings=(new RulesInspector())->inspect($graph);
        self::assertContains(OptimizerReport::CODE_SEM_CONTRADICTORY_RULES,array_column($findings,'code'));
        self::assertSame($before,serialize($graph));
        self::assertSame(2,(new OptimizerRunner())->statusCode((new OptimizerRunner())->run($graph)));
    }
    public static function possible(): iterable {
        yield 'overnight'=>[[['time_window',['start_time'=>'22:00','end_time'=>'02:00']],['time_range',['start_time'=>'23:00','end_time'=>'23:59']]]];
        yield 'absent historic id'=>[[['visited_node',['node_id'=>-99]]]];
        yield 'equal clock minute'=>[[['time_range',['start_time'=>'08:00','end_time'=>'08:00']]]];
        yield 'unknown timezone'=>[[['time',['operator'=>'between','source'=>'now','target'=>['2026-01-01T00:00:00','2025-12-31T23:00:00Z']]]]];
        yield 'strict null exists'=>[[['context_value',['key'=>'k','op'=>'==','value'=>null]],['context_value',['key'=>'k','operator'=>'exists']]]];
        yield 'custom pending'=>[[['custom_rule',['handler'=>'never_invoke']]]];
    }
    #[DataProvider('possible')]
    public function testNoFalseFatalOrError(array $conditions): void {
        $findings=(new RulesInspector())->inspect(self::graph($conditions));
        self::assertSame([],array_values(array_filter($findings,static fn($f)=>in_array($f['severity'],['ERROR','FATAL'],true))));
    }
    public function testInvalidCalendarAndUnknownParametersReportedWithoutWallClock(): void {
        $graph=self::graph([['date_range',['start_date'=>'2026-12-01','end_date'=>'2026-01-01']],
            ['time_window',['start'=>'tomorrow','end'=>'yesterday']]]);
        $f=(new RulesInspector())->inspect($graph);
        self::assertContains(OptimizerReport::CODE_SEM_TIME_RULE_INVERTED,array_column($f,'code'));
        self::assertContains('OPT-SEM-002',array_column($f,'code'));
        $previous=date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Auckland');
            self::assertSame($f,(new RulesInspector())->inspect($graph));
        } finally {date_default_timezone_set($previous);}
    }
    public function testDuplicateAliasesAndEmptyMembership(): void {
        $graph=self::graph([['context_value',['key'=>'k','op'=>'in','value'=>[]]],
            ['context_value',['key'=>'k','operator'=>'in','value'=>[]]]]);
        $f=(new RulesInspector())->inspect($graph);
        self::assertContains('OPT-SEM-001',array_column($f,'code'));
        self::assertContains('OPT-SEM-003',array_column($f,'code'));
        self::assertNotContains('FATAL',array_column($f,'severity'));
    }
    public function testTruncatedTraversalDoesNotCountQueuedEdgesOrClaimUnreachable(): void {
        $s=(new Simulator())->simulate(self::graph(),1);
        self::assertSame(1,$s['paths']);
        self::assertSame([0=>1,-3=>0],$s['edge_visits']);
        self::assertSame([0=>1,-1=>1,2=>0],$s['node_visits']);
        self::assertFalse($s['complete']);
        self::assertSame('max_paths',$s['stop_reason']);
        self::assertNotContains('OPT-DYN-001',array_column($s['findings'],'code'));
        self::assertSame('structural_edge_unique_paths',$s['analysis_kind']);
    }
    public function testWorkBoundAndExactPathBoundary(): void {
        $g=self::graph();
        $s=(new Simulator())->simulate($g,1000,0.5,2);
        self::assertFalse($s['complete']);
        self::assertSame('max_work',$s['stop_reason']);
        self::assertLessThanOrEqual(2,$s['work']);
        $s=(new Simulator())->simulate($g,2);
        self::assertTrue($s['complete']);
        self::assertSame(2,$s['paths']);
        self::assertSame(2,array_sum($s['terminal_hits']));
    }
    public function testReportExposesAnalysisNotUserKpis(): void {
        $report=(new OptimizerRunner())->run(self::graph(),1)->toArray();
        self::assertSame('structural_edge_unique_paths',$report['simulation']['analysis_kind']);
        self::assertFalse($report['simulation']['complete']);
        self::assertSame(1,$report['simulation']['paths']);
    }
    public function testRawDuplicateAndDisconnectedGraph(): void {
        $raw=new RawGraphData('raw',0,[['id'=>0],['id'=>-1,'is_terminal'=>true],['id'=>0]],
            [['id'=>0,'from'=>0,'to'=>-1]],[],[],[],[]);
        self::assertContains('OPT-STR-004',array_column((new GraphScanner())->scanRaw($raw),'code'));
        $raw=new RawGraphData('raw',0,[['id'=>0],['id'=>-1,'is_terminal'=>true],['id'=>4,'is_terminal'=>true]],
            [['id'=>0,'from'=>0,'to'=>-1]],[],[],[],[]);
        self::assertContains('OPT-STR-004',array_column((new GraphScanner())->scanRaw($raw),'code'));
    }
    public function testInvalidPluginFindingCannotSilentlyPass(): void {
        $p=new class implements OptimizerRulePluginInterface {
            public function analyze(Graph $graph): array { return [['code'=>'X','severity'=>'FATL','message'=>'broken']]; }
        };
        $this->expectException(InvalidArgumentException::class);
        (new OptimizerRunner(plugins:[$p]))->run(self::graph());
    }
    public function testInvalidModeAndBoundsRejected(): void {
        $runner=new OptimizerRunner();
        $this->expectException(InvalidArgumentException::class);
        $runner->statusCode(new OptimizerReport(),'stirct');
    }
    /** Deliberately simple independent recursive oracle for small graphs. */
    public function testCompleteTraversalMatchesIndependentOracle(): void {
        $graph=new Graph(rootNodeId:0,graphCode:'cyclic-oracle',
            nodesById:[new Node(0,false),new Node(-1,false),new Node(2,false),new Node(3,true)],
            edgesFrom:[
                0=>[new Edge(0,0,-1),new Edge(-3,0,2)],
                -1=>[new Edge(-8,-1,2),new Edge(4,-1,3)],
                2=>[new Edge(5,2,0),new Edge(6,2,3)],
            ]);
        $nodes=array_fill_keys(array_keys($graph->nodesById),0);
        $edges=array_fill_keys(array_keys($graph->edgesById),0);
        $terminal=[];$dead=[];$paths=0;
        $walk=function(int $node,array $history) use (&$walk,$graph,&$nodes,&$edges,&$terminal,&$dead,&$paths): void {
            ++$nodes[$node];
            if ($graph->nodesById[$node]->isTerminal) {
                $terminal[$node]=($terminal[$node]??0)+1;
                ++$paths;
                return;
            }
            $advanced=false;
            foreach ($graph->edgesFrom[$node] as $edge) {
                if (in_array($edge->id,$history,true)) continue;
                $advanced=true;
                ++$edges[$edge->id];
                $walk($edge->toNode,[...$history,$edge->id]);
            }
            if (!$advanced) {
                $dead[$node]=($dead[$node]??0)+1;
                ++$paths;
            }
        };
        $walk($graph->rootNodeId,[]);
        $s=(new Simulator())->simulate($graph,$paths);
        self::assertTrue($s['complete']);
        self::assertSame($paths,$s['paths']);
        self::assertSame($nodes,$s['node_visits']);
        self::assertSame($edges,$s['edge_visits']);
        self::assertSame($terminal,$s['terminal_hits']);
        self::assertSame($dead,$s['abandonment_hits']);
        self::assertSame(array_sum($nodes)-1,array_sum($edges));
        self::assertSame([],array_values(array_filter((new GraphScanner())->scan($graph),static fn($f)=>$f['severity']==='ERROR')));
        $bounded=(new Simulator())->simulate($graph,maxPaths:1000,maxWork:$s['work']);
        self::assertSame($s['paths'],$bounded['paths']);
        self::assertTrue($bounded['complete']);
    }

    public function testBranchExplosionStopsAtWorkBound(): void {
        $nodes=[];$edges=[];$e=0;
        // 24 diamonds: 2^24 terminal paths, 73 nodes, 96 edges.
        for ($i=0;$i<=72;$i++) $nodes[]=new Node($i,$i===72);
        for ($i=0;$i<72;$i+=3) {
            $edges[$i]=[new Edge($e++,$i,$i+1),new Edge($e++,$i,$i+2)];
            $edges[$i+1]=[new Edge($e++,$i+1,$i+3)];
            $edges[$i+2]=[new Edge($e++,$i+2,$i+3)];
        }
        $graph=new Graph(rootNodeId:0,graphCode:'diamonds',nodesById:$nodes,edgesFrom:$edges);
        $s=(new Simulator())->simulate($graph,maxPaths:1000000,maxWork:500);
        self::assertFalse($s['complete']);
        self::assertSame('max_work',$s['stop_reason']);
        self::assertSame(500,$s['work']);
        self::assertGreaterThan(0,$s['paths']);
        self::assertSame(array_sum($s['node_visits'])-1,array_sum($s['edge_visits']));
        self::assertSame($s['paths'],array_sum($s['terminal_hits'])+array_sum($s['abandonment_hits']));
        self::assertSame(['OPT-DYN-002'],array_column($s['findings'],'code'));
        self::assertSame($s,(new Simulator())->simulate($graph,maxPaths:1000000,maxWork:500));
    }

    public function testStructuralSimulationDoesNotExecuteOrClaimRules(): void {
        $g=self::graph([['context_value',['key'=>'k','operator'=>'==','value'=>123]]]);
        $s=(new Simulator())->simulate($g);
        self::assertSame(2,$s['paths']);
        self::assertFalse($s['rules_evaluated']);
        self::assertFalse($s['user_probabilities']);
        $report=(new OptimizerRunner())->run($g);
        self::assertSame(0,$report->summary()['errors']);
    }

    public static function invalidBounds(): iterable {
        yield [0,100,0.5];
        yield [1000001,100,0.5];
        yield [10,0,0.5];
        yield [10,1000001,0.5];
        yield [10,100,NAN];
        yield [10,100,INF];
        yield [10,100,-0.1];
        yield [10,100,1.1];
    }
    #[DataProvider('invalidBounds')]
    public function testInvalidSimulationBounds(int $paths,int $work,float $threshold): void {
        $this->expectException(InvalidArgumentException::class);
        (new Simulator())->simulate(self::graph(),$paths,$threshold,$work);
    }
    public function testMalformedDirectFindingCannotBeReportedAsSuccess(): void {
        $this->expectException(InvalidArgumentException::class);
        (new OptimizerReport())->addSemanticFinding(['code'=>'BAD','severity'=>'FATL','message'=>'invalid']);
    }
    public function testFatalPluginRecommendationCannotBypassPolicy(): void {
        $p=new class implements OptimizerRulePluginInterface {
            public function analyze(Graph $graph): array {return [['code'=>'FATAL','severity'=>'FATAL','message'=>'fatal','category'=>'recommendation']];}
        };
        $this->expectException(InvalidArgumentException::class);
        (new OptimizerRunner(plugins:[$p]))->run(self::graph());
    }
    public function testOptionalMetadataNotAProductionBlockingError(): void {
        $g=new Graph(rootNodeId:0,graphCode:'optional-metadata',nodesById:[new Node(0,false),new Node(1,true)],
            edgesFrom:[0=>[new Edge(0,0,1)]],defaultLang:'es');
        $r=(new OptimizerRunner())->run($g);
        self::assertContains('OPT-STR-005',array_column($r->structure(),'code'));
        self::assertSame(0,(new OptimizerRunner())->statusCode($r));
    }
    public function testRawIllegalCycleAndNoTerminalPath(): void {
        $raw=new RawGraphData('raw',0,[['id'=>0],['id'=>1,'is_terminal'=>true]],
            [['id'=>0,'from'=>0,'to'=>0],['id'=>1,'from'=>0,'to'=>1]],[],[],[],[]);
        self::assertContains('OPT-STR-003',array_column((new GraphScanner())->scanRaw($raw),'code'));
        $raw=new RawGraphData('raw',0,[['id'=>0],['id'=>1],['id'=>2],['id'=>3,'is_terminal'=>true]],
            [['id'=>0,'from'=>0,'to'=>1],['id'=>1,'from'=>0,'to'=>3],
             ['id'=>2,'from'=>1,'to'=>2],['id'=>3,'from'=>2,'to'=>1]],[],[],[],[]);
        $f=(new GraphScanner())->scanRaw($raw);
        self::assertContains('EK-GRAPH-051',array_column($f,'ek_code'));
    }

}
