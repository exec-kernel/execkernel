<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Exporter\MermaidExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayMode;
use ExecKernel\Replay\ReplayRequest;
use ExecKernel\Replay\ReplayStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../Fixtures/SqlGraphFixture.php';

final class RuntimeIdsOutputsAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function payload(): array
    {
        return [
            'graph_code'=>'signed-ids','graph_id'=>42,'root_node_id'=>-7,
            'default_lang'=>'es','allowed_langs'=>['en','es','ca'],
            'nodes'=>[
                ['id'=>-7,'is_terminal'=>false],
                ['id'=>0,'is_terminal'=>false],
                ['id'=>-9,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>0,'from'=>-7,'to'=>0],
                ['id'=>-11,'from'=>0,'to'=>-7],
                ['id'=>-42,'from'=>-7,'to'=>-9],
            ],
            'conditions'=>[
                ['edge_id'=>-42,'rule'=>'selected_edge','params'=>['edgeId'=>0]],
                ['edge_id'=>-42,'rule'=>'visited_node','params'=>['nodeId'=>0]],
            ],
            'metadata'=>[
                ['id'=>-3,'node_id'=>-7,'lang'=>'es','title'=>'Inicio'],
                ['id'=>0,'node_id'=>-9,'lang'=>'es','title'=>'Fin'],
            ],
            'labels'=>[
                ['edge_id'=>0,'lang'=>'es','text'=>'Avanzar'],
            ],
            'outputs'=>[
                ['node_id'=>-9,'type'=>'redirect','url'=>'https://example.test/shared'],
                ['node_id'=>-9,'type'=>'content','content'=>'English','lang'=>'en'],
                ['node_id'=>-9,'type'=>'content','content'=>'Español','lang'=>'es'],
                ['node_id'=>-9,'type'=>'content','content'=>'Shared'],
                ['node_id'=>-9,'type'=>'content','content'=>'Second English','lang'=>'en','label'=>'Next'],
                ['node_id'=>-9,'type'=>'content','content'=>'Segundo español','lang'=>'es'],
            ],
        ];
    }

    private static function engine(?FlowSecurityPolicy $policy = null): ExecKernel
    {
        $clock = FixedTimeProvider::fromTimestamp(self::NOW);
        if ($policy === null) {
            return (new ExecKernelFactory())->build(timeProvider:$clock);
        }
        $dispatcher = new FlowEventsDispatcher();
        $navigator = new Navigator(new ConditionEvaluator([], $dispatcher,$clock),new CycleBreaker($dispatcher),$dispatcher,securityPolicy:$policy);

        return new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,timeProvider:$clock);
    }

    public static function formats(): iterable
    {
        foreach (['array','json','flowdsl','mermaid-rich','sqlite'] as $format) {
            yield $format => [$format];
        }
    }

    #[DataProvider('formats')]
    public function testSignedIdentifiersExecuteFromEachSource(string $format): void
    {
        $p = self::payload();
        $base = (new ArrayGraphLoader($p))->load($p['graph_code']);
        $graph = match ($format) {
            'array'=>$base,
            'json'=>(new JsonGraphLoader())->load(json_encode($p,JSON_THROW_ON_ERROR)),
            'flowdsl'=>(new DslGraphLoader())->load((new FlowDslExporter())->export($base)),
            'mermaid-rich'=>(new ArrayGraphLoader((new MermaidImporter(engineVersion:'1.0.0'))->import(
                (new MermaidExporter())->export($base,mode:'rich'),
            )))->load($p['graph_code']),
            'sqlite'=>self::sqlGraph($p),
        };
        self::assertEquals($base,$graph);
        $engine = self::engine();
        $start = $engine->start($graph,'en');
        self::assertSame(-7,$start->state->currentNodeId);
        self::assertSame(-7,$start->payload['node_id']);
        self::assertSame([0,-42],array_column($start->payload['edges'],'id'));
        self::assertSame([true,false],array_column($start->payload['edges'],'enabled'));
        $zero = $engine->choose($graph,$start->state,0,'en');
        self::assertSame(0,$zero->state->currentNodeId);
        self::assertSame(0,$zero->payload['node_id']);
        self::assertSame([0],$zero->state->history->edges());
        $restored = $engine->resume($graph,SessionState::fromArray($zero->state->toArray()),'en');
        self::assertSame($zero->state->toArray(),$restored->state->toArray());
        $back = $engine->choose($graph,$restored->state,-11,'en');
        self::assertSame(-7,$back->state->currentNodeId);
        self::assertSame([0,-11],$back->state->history->edges());
        self::assertSame([false,true],array_column($back->payload['edges'],'enabled'));
        self::assertSame('cycle_blocked',$back->payload['edges'][0]['disabled_reason']);
        try {
            $engine->choose($graph,$back->state,0,'en');
            self::fail('Edge zero was reused.');
        } catch (ExecKernelException $exception) {
            self::assertSame('EK-SEC-CYC-001',$exception->ekCode);
        }
        $end = $engine->choose($graph,$back->state,-42,'en');
        self::assertSame(-9,$end->state->currentNodeId);
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame([0,-11,-42],$end->state->history->edges());
        self::assertSame([-7,0,-7,-9],$end->state->history->nodes());
        self::assertSame([null,'en',null,'en'],array_column($end->payload['outputs'],'lang'));
        self::assertSame([null,'English','Shared','Second English'],array_column($end->payload['outputs'],'content'));
        self::assertNull($end->payload['outputs'][0]['label']);
    }

    private static function sqlGraph(array $p): Graph
    {
        $pdo = new PDO('sqlite::memory:',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        SqlGraphFixture::createSchema($pdo);
        SqlGraphFixture::insertPayload($pdo,$p);

        return (new SqlGraphLoader(new SqlGraphRepository($pdo)))->load($p['graph_code']);
    }

    public function testSecurityPolicyCanForbidZeroAndNegativeEdges(): void
    {
        $graph = (new ArrayGraphLoader(self::payload()))->load('signed-ids');
        $engine = self::engine(new FlowSecurityPolicy(forbiddenEdges:[0,-42]));
        $start = $engine->start($graph,'es');
        self::assertSame([false,false],array_column($start->payload['edges'],'enabled'));
        self::assertSame(['policy_forbidden','policy_forbidden'],array_column($start->payload['edges'],'disabled_reason'));
        foreach ([0,-42] as $edgeId) {
            try {
                $engine->choose($graph,$start->state,$edgeId,'es');
                self::fail('Forbidden edge accepted.');
            } catch (ExecKernelException $exception) {
                self::assertSame('EK-SEC-POL-001',$exception->ekCode);
            }
        }
        self::assertSame([],$start->state->history->edges());
    }

    public static function outputCases(): iterable
    {
        yield 'requested exact'=>['en','es',true,[null,'en',null,'en'],[null,'English','Shared','Second English']];
        yield 'requested default'=>['ca','es',true,[null,'es',null,'es'],[null,'Español','Shared','Segundo español']];
        yield 'first localized fallback'=>['ca',null,true,[null,'en',null,'en'],[null,'English','Shared','Second English']];
        yield 'neutral only'=>['es','es',false,[null,null],[null,'Shared']];
    }

    #[DataProvider('outputCases')]
    public function testNeutralOutputsAlwaysSurviveOrderedLanguageFallback(
        string $lang,?string $defaultLang,bool $localized,array $langs,array $contents,
    ): void {
        $p = self::payload();
        $p['default_lang'] = $defaultLang;
        if (!$localized) {
            $p['outputs'] = array_values(array_filter($p['outputs'],fn($o)=>!isset($o['lang'])));
        }
        $graph = (new ArrayGraphLoader($p))->load('signed-ids');
        $engine = self::engine();
        $state = $engine->start($graph,$lang)->state;
        $state = $engine->choose($graph,$state,0,$lang)->state;
        $state = $engine->choose($graph,$state,-11,$lang)->state;
        $end = $engine->choose($graph,$state,-42,$lang);
        self::assertSame($langs,array_column($end->payload['outputs'],'lang'));
        self::assertSame($contents,array_column($end->payload['outputs'],'content'));
        self::assertSame('https://example.test/shared',$end->payload['outputs'][0]['url']);
        self::assertSame($end->payload,$engine->resume($graph,$end->state,$lang)->payload);
    }

    public function testTerminalZeroAndNoOutputsAreValid(): void
    {
        $graph = (new DslGraphLoader())->load('flow zero-terminal { nodes { node -7 root {} node 0 terminal {} } edges { edge -42: -7 -> 0 {} } }');
        $engine = self::engine();
        $start = $engine->start($graph,'es');
        self::assertTrue($start->payload['edges'][0]['enabled']);
        $end = $engine->choose($graph,$start->state,-42,'es');
        self::assertSame(0,$end->state->currentNodeId);
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame([],$end->payload['outputs']);
    }

    public function testReplayNeverConvertsMissingSelectionIntoEdgeZero(): void
    {
        $graph = (new DslGraphLoader())->load('flow replay-zero { nodes { node -7 root {} node 0 terminal {} } edges { edge 0: -7 -> 0 {} } }');
        $dispatcher = new FlowEventsDispatcher();
        $navigator = new Navigator(new ConditionEvaluator([], $dispatcher,FixedTimeProvider::fromTimestamp(self::NOW)),new CycleBreaker($dispatcher),$dispatcher);
        $replay = new ReplayEngine($navigator);
        $request = fn(?int $edge)=>new ReplayRequest(
            mode:ReplayMode::REEVALUATION,
            initialNodeId:-7,
            initialContext:[],
            initialTimestamp:self::NOW,
            steps:[new ReplayStep(0,-7,0,$edge,[0],[],self::NOW+1)],
            graph:$graph,graphCode:$graph->graphCode,
        );
        $result = $replay->replay($request(0));
        self::assertSame(0,$result->finalNodeId);
        self::assertFalse($result->divergenceReport->hasDivergences());
        try {
            $replay->replay($request(null));
            self::fail('Missing selected_edge was interpreted as zero.');
        } catch (ReplayMissingSessionDataException $exception) {
            self::assertSame('selected_edge_missing',$exception->context['reason']);
        }
    }
}
