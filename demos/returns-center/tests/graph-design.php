<?php
declare(strict_types=1);

// Design gate, executed against the installed private RC2 package (not source checkout).
require getenv('SHOWCASE_TEST_AUTOLOAD') ?: '/app/returns-center/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Exceptions\ExecKernelException;

function check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function available(array $edges):array {
    $ids=array_column(array_values(array_filter($edges,static fn($e)=>($e['availability']??null)==='available')),'id');
    sort($ids);
    return $ids;
}
function expected(array $actual,array $expected,string $label):void {
    sort($expected);
    check($actual===$expected,$label.': expected '.json_encode($expected).' got '.json_encode($actual));
}
function timestamp(string $s):int {return (new DateTimeImmutable($s))->getTimestamp();}
function loadJson(string $path):array {return json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);}

$fixtureRoot=getenv('RETURNS_TEST_ROOT') ?: __DIR__.'/..';
$definition=loadJson($fixtureRoot.'/graphs/returns-center.v1.json');
$fixtures=loadJson($fixtureRoot.'/fixtures/orders.v1.json');
$clock=timestamp($fixtures['simulation_clock']);
$loader=new ArrayGraphLoader($definition,compatibilityMode:CompatibilityMode::STRICT);
$graph=$loader->load('returns-center');
check(count($graph->nodesById)===12,'Graph node count');
check(count($graph->edgesById)===15,'Graph edge count');
$engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp($clock));
$store=new InMemorySessionStore();
$client=new ExecKernelLocalClient(new ExecKernelLocalAdapter($engine,$loader,$store));
$inspection=$client->inspect('returns-center');
check(count($inspection->nodes)===12&&count($inspection->edges)===15&&count($inspection->labels)===30,'SDK inspect');
$items=[];
foreach($fixtures['orders'] as $order){
    foreach($order['items'] as $item){
        $id=$item['id'];
        check(!isset($items[$id]),'Duplicate fixture line');
        check($item['price_minor']>=0&&is_int($item['price_minor']),'Invalid fixture price');
        check(timestamp($order['delivered_at'])<=$clock,'Future fixture delivery');
        $items[$id]=['order_id'=>$order['id'],'item_id'=>$id,'delivered_at'=>timestamp($order['delivered_at'])]+$item['facts'];
    }
}
check(count($items)===7&&count($fixtures['orders'])===6,'Fixture counts');

$paths=[
 // [line, reason, gate, available choices after gate, selected resolution, terminal, lang]
 ['1042-A','changed_mind',201,[401,402],401,90,'en'],
 ['1042-A','changed_mind',201,[401,402],402,91,'es'],
 ['1042-B','changed_mind',201,[401],401,90,'en'],
 ['1031-A','changed_mind',202,[502],502,95,'es'],
 ['1028-A','changed_mind',202,[501],501,93,'en'],
 ['1040-A','changed_mind',203,[],null,95,'es'],
 ['1042-A','defective',301,[601,602,603],601,91,'en'],
 ['1042-A','defective',301,[601,602,603],602,92,'es'],
 ['1042-B','defective',301,[603],603,93,'en'],
 ['1015-A','defective',301,[602,603],602,92,'es'],
 ['1003-A','defective',302,[701],701,93,'en'],
 ['1040-A','defective',301,[603],603,93,'es'],
];
$seen=[];
foreach($paths as [$line,$reason,$gate,$choices,$resolution,$terminal,$lang]){
    $start=$client->start('returns-center',$items[$line],$lang);
    $sid=$start->sessionId;
    try{
        check($start->nodeId===10,'Initial reason step');
        expected(available($start->payload->edges),[],'No reason candidate');
        $before=$store->load($sid)->toArray();
        $selection=$reason==='changed_mind'?101:102;
        $candidate=new Context(['reason'=>$reason]);
        $preview=$engine->getPayload($graph,$store->load($sid),$lang,contextUpdates:$candidate);
        expected(available($preview['edges']),[$selection],'Preview '.$line);
        check($store->load($sid)->toArray()===$before,'Preview changed stored state');
        // The graph rejects the wrong reason edge and preserves state/context.
        $blocked=$selection===101?102:101;
        $rejected=false;
        try{$client->navigate($start,$blocked,['reason'=>$reason]);}
        catch(ExecKernelException $e){$rejected=true;check($e->code()==='EK-SEC-NAV-002','Unexpected rejected reason code '.$e->code());}
        check($rejected&&$store->load($sid)->toArray()===$before,'Wrong reason accepted/mutated');
        $assess=$client->navigate($start,$selection,['reason'=>$reason]);$seen[$selection]=true;
        check($assess->context['reason']===$reason,'Reason not committed');
        expected(available($assess->payload->edges),[$gate],'Policy '.$line.' '.$reason);
        $assessmentSnapshot=$store->load($sid)->toArray();
        foreach($assess->payload->edges as $edge){
            if(($edge['availability']??null)==='blocked'){
                $denied=false;
                try{$client->navigate($assess,$edge['id']);}
                catch(ExecKernelException $e){$denied=true;check($e->code()==='EK-SEC-NAV-002','Unexpected policy rejection '.$e->code());}
                check($denied&&$store->load($sid)->toArray()===$assessmentSnapshot,'Blocked policy gate changed state');
            }
        }
        $next=$client->navigate($assess,$gate);$seen[$gate]=true;
        // A blocked action must not persist a new state. Resume reads the same actual node.
        if(!$next->isTerminal){
            expected(available($next->payload->edges),$choices,'Resolution '.$line);
            $snapshot=$store->load($sid)->toArray();
            foreach($next->payload->edges as $edge){
                if(($edge['availability']??null)==='blocked'){
                    $denied=false;
                    try{$client->navigate($next,$edge['id']);}
                    catch(ExecKernelException $e){$denied=true;check($e->code()==='EK-SEC-NAV-002','Unexpected resolution error '.$e->code());}
                    check($denied&&$store->load($sid)->toArray()===$snapshot,'Blocked resolution changed state');
                }
            }
            $restored=$client->resume($sid,$lang);
            check($restored->nodeId===$next->nodeId&&$restored->history===$next->history,'Restore mismatch');
            check(is_int($resolution),'Missing selected resolution');
            $next=$client->navigate($restored,$resolution);$seen[$resolution]=true;
        }
        check($next->isTerminal&&$next->nodeId===$terminal,'Wrong terminal '.$line);
        check(count($next->payload->outputs)===1&&$next->payload->outputs[0]['lang']===$lang,'Missing localized terminal output');
        check($client->resume($sid,$lang)->nodeId===$terminal,'Terminal restore failed');
        $terminalSnapshot=$store->load($sid)->toArray();
        $otherLang=$lang==='en'?'es':'en';
        $translated=$client->resume($sid,$otherLang);
        check($translated->nodeId===$terminal&&$translated->payload->outputs[0]['lang']===$otherLang,'Language restore failed');
        check($store->load($sid)->toArray()===$terminalSnapshot,'Language restore changed session');
        echo 'SCENARIO_PASS '.$line.' '.$reason.' -> '.$terminal.' '.$lang.PHP_EOL;
    }finally{check($client->destroy($sid),'Destroy failed');}
}
check(count($seen)===15,'Not all graph edges executed: '.json_encode(array_keys($seen)));

// Integer-second boundaries of the actual time rule: <=30d / <=90d.
foreach([
    ['changed_mind',2591999,201],['changed_mind',2592000,201],['changed_mind',2592001,202],
    ['defective',7775999,301],['defective',7776000,301],['defective',7776001,302],
] as [$reason,$age,$gate]){
    $context=$items['1042-A'];$context['delivered_at']=$clock-$age;
    $s=$client->start('returns-center',$context,'en');
    try{
        $a=$client->navigate($s,$reason==='changed_mind'?101:102,['reason'=>$reason]);
        expected(available($a->payload->edges),[$gate],'Boundary '.$reason.' '.$age);
        echo 'BOUNDARY_PASS '.$reason.' '.$age.' -> '.$gate.PHP_EOL;
    }finally{$client->destroy($s->sessionId);}
}
echo "RETURNS_GRAPH_DESIGN_PASS\n";
