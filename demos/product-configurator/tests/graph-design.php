<?php
declare(strict_types=1);

// Design gate: installed RC2 only. This is a test projector, not business HTTP code.
require getenv('SHOWCASE_TEST_AUTOLOAD') ?: '/app/product-configurator/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Exceptions\ExecKernelException;

function check(bool $b,string $why):void{if(!$b)throw new RuntimeException($why);}
function available(array $edges):array{
    $ids=array_column(array_values(array_filter($edges,static fn($e)=>($e['availability']??null)==='available')),'id');sort($ids);return $ids;
}
function readJson(string $p):array{return json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR);}
$fixtureRoot=getenv('CONFIGURATOR_TEST_ROOT')?:__DIR__.'/..';
$catalog=readJson($fixtureRoot.'/fixtures/catalog.v1.json');
$definition=readJson($fixtureRoot.'/graphs/product-configurator.v1.json');
$loader=new ArrayGraphLoader($definition,compatibilityMode:CompatibilityMode::STRICT);
$graph=$loader->load('product-configurator');
$engine=(new ExecKernelFactory())->build();
$store=new InMemorySessionStore();
$client=new ExecKernelLocalClient(new ExecKernelLocalAdapter($engine,$loader,$store));
$inspect=$client->inspect('product-configurator');
check(count($inspect->nodes)===27&&count($inspect->edges)===39&&count($inspect->labels)===78,'Graph inspection counts');

$categories=['cpu','board','ram','gpu','psu'];
$base=$catalog['base_bundle']['price_minor'];
$parts=[];
foreach($categories as $cat){
    foreach($catalog['components'][$cat] as $part){
        check(!isset($parts[$part['id']])&&is_int($part['price_minor'])&&$part['price_minor']>0,'Invalid component fixture');
        $parts[$part['id']]=$part+['category'=>$cat];
    }
}
check(count($parts)===13,'Catalog count');
$nodeCategories=[10=>'cpu',20=>'board',30=>'ram',40=>'gpu',50=>'psu',70=>'gpu'];
$edgeBase=[10=>101,20=>201,30=>301,40=>401,50=>501,70=>701];

// Only derive factual fields and arithmetic, using already committed IDs plus candidate.
// Deliberately does not determine compatibility/availability.
function candidate(array $ctx,int $node,array $part,array $parts,array $categories,int $base):array{
    $cat=$part['category'];$s=$part['spec'];
    $patch=['choice'=>$part['id'],$cat.'_id'=>$part['id']];
    if($node===10)$patch['cpu_socket']=$s['socket'];
    if($node===20)$patch['board_memory']=$s['memory'];
    if($node===30)$patch['ram_gb']=$s['capacity_gb'];
    if($node===40||$node===70){
        $patch['gpu_vram_gb']=$s['vram_gb'];$patch['gpu_min_psu_w']=$s['min_psu_w'];
        if($node===40)$patch['initial_gpu_id']=$part['id'];
    }
    if($node===50)$patch['psu_w']=$s['watts'];
    $merged=array_replace($ctx,$patch);$total=$base;
    foreach($categories as $c)if(isset($merged[$c.'_id']))$total+=$parts[$merged[$c.'_id']]['price_minor'];
    $patch['total_minor']=$total;$patch['remaining_minor']=$ctx['budget_minor']-$total;
    return $patch;
}
// Independent oracle strictly for test assertions. No business code imports it.
function expectedCompatibility(array $ctx,int $node,array $part):bool{
    $s=$part['spec'];
    return match($node){
        10=>true,
        20=>$s['socket']===$ctx['cpu_socket'],
        30=>$s['memory']===$ctx['board_memory']&&($ctx['profile']!=='virtualization'||$s['capacity_gb']>=64),
        40,70=>$s['vram_gb']>=match($ctx['profile']){'ai'=>16,'video'=>12,default=>8}
            &&($node!==70||($s['min_psu_w']<=$ctx['psu_w']&&$part['id']!==$ctx['initial_gpu_id'])),
        50=>$s['watts']>=$ctx['gpu_min_psu_w'],
        default=>throw new RuntimeException('Unexpected test node')
    };
}
$paths=[
    ['development',100000,['cpu-l4','board-l4','ram-d4-32','gpu-8','psu-650'],601,null,90,'en'],
    ['virtualization',100000,['cpu-l4','board-l4','ram-d4-64','gpu-12','psu-650'],602,null,91,'es'],
    ['ai',150000,['cpu-a5','board-a5','ram-d5-32','gpu-16','psu-850'],603,'keep',91,'en'],
    ['video',150000,['cpu-a5','board-a5','ram-d5-64','gpu-16','psu-850'],603,'gpu-12',90,'es'],
    ['development',100000,['cpu-l4','board-l4','ram-d4-32','gpu-12','psu-650'],603,'gpu-8',90,'en'],
    ['development',220000,['cpu-a5','board-a5','ram-d5-32','gpu-8','psu-850'],603,'gpu-16',90,'es'],
    ['virtualization',100000,['cpu-l4','board-l4','ram-d4-64','gpu-8','psu-650'],601,null,90,'en'],
    ['video',220000,['cpu-l4','board-l4','ram-d4-32','gpu-12','psu-650'],603,'keep',90,'es'],
];
$seen=[];$previews=0;$rejected=0;$terminals=[];$exactBudget=false;
foreach($paths as [$profile,$budget,$choices,$review,$revised,$terminal,$lang]){
    $dto=$client->start('product-configurator',['profile'=>$profile,'budget_minor'=>$budget,'total_minor'=>$base,'remaining_minor'=>$budget-$base],$lang);
    $id=$dto->sessionId;
    $select=function(string $partId)use(&$dto,$id,$store,$engine,$graph,$client,$catalog,$parts,$categories,$base,$nodeCategories,$edgeBase,$lang,&$seen,&$previews,&$rejected):void{
        $node=$dto->nodeId;$ctx=$dto->context;$cat=$nodeCategories[$node];
        $baseline=$store->load($id)->toArray();$chosen=null;
        foreach($catalog['components'][$cat] as $i=>$p){
            $p=$parts[$p['id']];$edge=$edgeBase[$node]+$i;
            $patch=candidate($ctx,$node,$p,$parts,$categories,$base);
            $preview=$engine->getPayload($graph,$store->load($id),$lang,contextUpdates:new Context($patch));
            $expected=$node===70?[704]:[];
            $compatible=expectedCompatibility($ctx,$node,$p);
            if($compatible)$expected[]=$edge;
            sort($expected);
            check(available($preview['edges'])===$expected,'Preview mismatch node='.$node.' part='.$p['id'].' profile='.$ctx['profile'].' expected='.json_encode($expected).' actual='.json_encode(available($preview['edges'])));
            check($store->load($id)->toArray()===$baseline,'Candidate preview mutated store');
            $previews++;
            if(!$compatible){
                $denied=false;try{$client->navigate($dto,$edge,$patch);}
                catch(ExecKernelException $e){$denied=true;check($e->code()==='EK-SEC-NAV-002','Unexpected code '.$e->code());}
                check($denied&&$store->load($id)->toArray()===$baseline,'Incompatible selection mutated state');
                $rejected++;
            }
            if($p['id']===$partId){check($compatible,'Test chose incompatible option');$chosen=[$edge,$patch];}
        }
        check($chosen!==null,'No selected fixture');
        [$edge,$patch]=$chosen;
        // Another candidate's edge must not accept this candidate.
        $wrong=$edge===$edgeBase[$node]?$edge+1:$edgeBase[$node];
        $denied=false;try{$client->navigate($dto,$wrong,$patch);}
        catch(ExecKernelException $e){$denied=true;check($e->code()==='EK-SEC-NAV-002','Wrong candidate rejection');}
        check($denied&&$store->load($id)->toArray()===$baseline,'Wrong edge accepted candidate');$rejected++;
        $dto=$client->navigate($dto,$edge,$patch);$seen[$edge]=true;
        foreach($patch as $k=>$v)check($dto->context[$k]===$v,'Context did not commit '.$k);
        $restore=$client->resume($id,$lang);
        check($restore->nodeId===$dto->nodeId&&$restore->context===$dto->context&&$restore->history===$dto->history,'Resume mismatch');
        $dto=$restore;
        check($dto->nodeId===1000+$edge&&available($dto->payload->edges)===[2000+$edge],'Component acknowledgement node');
        $dto=$client->navigate($dto,2000+$edge);$seen[2000+$edge]=true;
    };
    try{
        foreach($choices as $partId)$select($partId);
        check($dto->nodeId===60,'Missing review');
        $total=$base;foreach($choices as $partId)$total+=$parts[$partId]['price_minor'];
        check($dto->context['total_minor']===$total&&$dto->context['remaining_minor']===$budget-$total,'Total mismatch');
        if($total===$budget)$exactBudget=true;
        $expected=$total<=$budget?[601,603]:[602,603];
        check(available($dto->payload->edges)===$expected,'Budget availability mismatch');
        $before=$store->load($id)->toArray();$denied=false;
        try{$client->navigate($dto,$total<=$budget?602:601);}
        catch(ExecKernelException $e){$denied=true;check($e->code()==='EK-SEC-NAV-002','Budget rejection');}
        check($denied&&$store->load($id)->toArray()===$before,'Wrong budget terminal accepted');$rejected++;
        $dto=$client->navigate($dto,$review);$seen[$review]=true;
        if($review===603){
            $original=$dto->context['gpu_id'];$psu=$dto->context['psu_id'];$oldTotal=$total;
            if($revised==='keep'){
                $before=$store->load($id)->toArray();
                foreach($catalog['components']['gpu'] as $i=>$p){
                    $p=$parts[$p['id']];
                    $patch=candidate($dto->context,70,$p,$parts,$categories,$base);
                    $preview=$engine->getPayload($graph,$store->load($id),$lang,contextUpdates:new Context($patch));
                    $expected=expectedCompatibility($dto->context,70,$p)?[701+$i,704]:[704];
                    check(available($preview['edges'])===$expected&&$store->load($id)->toArray()===$before,'Keep path preview changed or unavailable');$previews++;
                }
                // Even if no alternative matches, the keep path remains available.
                $dto=$client->navigate($dto,704);$seen[704]=true;
                check($dto->nodeId===1704&&available($dto->payload->edges)===[2704],'Keep acknowledgement');
                $dto=$client->navigate($dto,2704);$seen[2704]=true;
                check($dto->context['gpu_id']===$original&&$dto->context['total_minor']===$oldTotal,'Keep mutated configuration');
            }else{
                $select($revised);
                $total=$oldTotal-$parts[$original]['price_minor']+$parts[$revised]['price_minor'];
                check($dto->context['initial_gpu_id']===$original&&$dto->context['gpu_id']===$revised&&$dto->context['psu_id']===$psu,'Reconsider changed wrong fields');
            }
            check($dto->nodeId===80&&$dto->context['total_minor']===$total&&$dto->context['remaining_minor']===$budget-$total,'Revised total mismatch');
            $finish=$total<=$budget?801:802;
            check(available($dto->payload->edges)===[$finish],'Revised budget/one reconsideration mismatch');
            $dto=$client->navigate($dto,$finish);$seen[$finish]=true;
        }
        check($dto->isTerminal&&$dto->nodeId===$terminal,'Wrong terminal');
        check($dto->payload->outputs[0]['lang']===$lang,'Terminal language');
        $terminals[$terminal]=true;
        $snapshot=$store->load($id)->toArray();
        $other=$client->resume($id,$lang==='es'?'en':'es');
        check($other->nodeId===$terminal&&$other->payload->outputs[0]['lang']!==$lang&&$store->load($id)->toArray()===$snapshot,'Language changed state');
        echo 'CONFIGURATOR_SCENARIO_PASS '.$profile.' '.$budget.' '.$total.' -> '.$terminal.' '.$lang.PHP_EOL;
    }finally{check($client->destroy($id),'Destroy failed');}
}
check(count($seen)===39,'Missing edges: '.json_encode(array_keys($seen)));
check(count($terminals)===2&&$exactBudget,'Terminal/budget boundary coverage');
echo 'CONFIGURATOR_PREVIEW_PASS '.$previews.' rejected '.$rejected.PHP_EOL;
echo "CONFIGURATOR_GRAPH_DESIGN_PASS 39 2\n";
