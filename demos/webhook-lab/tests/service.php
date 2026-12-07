<?php
declare(strict_types=1);

$root='/app/webhook-lab';
require $root.'/vendor/autoload.php';
require $root.'/shared/VisitorStore.php';
foreach(['Delivery','WebhookLabService'] as $name)require $root.'/src/'.$name.'.php';

use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Webhooks\{CurlWebhookTransport,WebhookRequest,WebhookTransportInterface,WebhookTransportResponse,WebhookTimeoutException};
use Showcase\WebhookLab\{Delivery,Problem,WebhookLabService};

function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function reject(callable $f,int $status,string $error):void{
    try{$f();}catch(Problem $e){check($e->status===$status&&$e->error===$error,'Wrong rejection '.$e->status.' '.$e->error);return;}
    throw new RuntimeException('Missing rejection '.$error);
}
function choose(WebhookLabService $s,string $t,array $r,int $edge,array $values,string $lang='en'):array{
    return $s->choose($t,$r['workspaceId'],$r['runId'],$r['revision'],$edge,$lang,$values);
}
function resetRun(WebhookLabService $s,string $t,array $r,string $lang='en'):array{
    return $s->reset($t,$r['workspaceId'],$r['runId'],$r['revision'],$lang);
}
function snapshot(PDO $db):array{return [
    $db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM webhook_lab_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)
];}
function run(WebhookLabService $s):array{
    $w=$s->workspace(null);$t=$w['token'];$id=$w['workspace']['workspaceId'];
    check($s->read($t,'en')===null,'Empty workspace');
    return [$t,$s->start($t,$id,'en')];
}
function verify(array $r,int $step,array $context,string $status):void{
    check($r['state']['nodeId']===[10,20,90][$step]&&$r['state']['isTerminal']===($step===2),'Node');
    check($r['state']['history']['nodes']===array_slice([10,20,90],0,$step+1)&&$r['state']['history']['edges']===array_slice([101,201],0,$step),'History');
    check($r['state']['context']===$context&&$r['payload']['outputs']===[],'Context/outputs');
    check($r['payload']['nodeId']===$r['state']['nodeId']&&$r['payload']['type']===($step===2?'terminal':'node'),'Payload');
    if($step<2)check(count($r['payload']['edges'])===1&&$r['payload']['edges'][0]['id']===[101,201][$step]&&$r['payload']['edges'][0]['availability']==='available'&&count($r['payload']['extras']['inputs'])===2,'Actual edge/metadata');
    else check($r['payload']['edges']===[]&&$r['payload']['extras']===null,'Terminal metadata');
    check($r['delivery']['status']===$status,'Delivery status: '.json_encode($r['delivery']));
    if($step<2)check($r['delivery']===Delivery::initial(),'Premature delivery');
    if($status==='received'){
        $d=$r['delivery'];check($d['attemptsObserved']===1&&$d['httpStatus']===200&&$d['receivedBody']===$d['request']['body'],'Actual receipt');
        $b=json_decode($d['receivedBody'],true,16,JSON_THROW_ON_ERROR);
        check($b['event']===Delivery::EVENT&&$b['graph']==='webhook-lab'&&$b['context_scope']==='result'&&$b['node_id']===90&&$b['session_id']===$r['runId']&&$b['context']===$context&&$b['outputs']===[],'Exact event and context');
        check(!array_key_exists('secret',$b)&&!array_key_exists('headers',$b),'No credentials');
    }
}
final class ObservedTransport implements WebhookTransportInterface
{
    public array $requests=[];
    public array $responses=[];
    public function __construct(private PDO $db,private string $fault='none'){}
    public function send(WebhookRequest $r):WebhookTransportResponse{
        $b=json_decode($r->body,true,16,JSON_THROW_ON_ERROR);
        $q=$this->db->prepare('SELECT * FROM webhook_lab_runs WHERE handle=?');$q->execute([$b['session_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
        check($row!==false,'POST before commit');
        $state=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);
        // Serializer envelope and exact context verified by separate read.
        check(str_contains($row['state_json'],'"current_node":90')&&str_contains($row['state_json'],'"priority"'),'POST before terminal persisted');
        check(json_decode($row['delivery_json'],true)===Delivery::initial('unconfirmed'),'Delivery not recorded before send');
        $this->requests[]=$r;
        $res=match($this->fault){
            'timeout'=>throw new WebhookTimeoutException('injected timeout'),
            'http'=>new WebhookTransportResponse(503,'{"error":"unavailable"}'),
            'mismatch'=>new WebhookTransportResponse(200,'{}'),
            default=>(new CurlWebhookTransport())->send($r)
        };
        $this->responses[]=$res;return $res;
    }
}
$dir=sys_get_temp_dir().'/webhook-lab-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
    check((new PerformanceBudget())->customRuleMaxMs===null,'Budget');
    $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
    $transport=new ObservedTransport($db);
    $s=new WebhookLabService($dir,$root,newDelivery:fn()=>new Delivery($transport));
    $d=$s->definition();$src=$s->source();
    check($d['graphCode']==='webhook-lab'&&$d['rootNodeId']===10&&array_column($d['nodes'],'id')===[10,20,90]&&array_column($d['edges'],'id')===[101,201]&&$d['conditions']===[],'Definition');
    check($d['webhook']===['nodeId'=>90,'event'=>Delivery::EVENT,'url'=>Delivery::URL],'Subscription');
    check($src['json']===file_get_contents($root.'/graphs/webhook-lab.v1.json'),'Exact source');
    $rt=(new SchemaImporter(strict:true))->importDsl($src['dsl']);
    check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$src['dsl'],'Real DSL roundtrip');
    echo "A03_FIXED_GRAPH_WEBHOOK_AND_SOURCE_ROUNDTRIP_PASS\n";
    $p=['product'=>'monitor-27','quantity'=>4];$q=['warehouse'=>'valencia','priority'=>'urgent'];
    [$t,$r]=run($s);verify($r,0,[],'not_triggered');
    check($r['payload']['extras']['inputs'][0]['key']==='product'&&$r['payload']['extras']['inputs'][1]['min']===1,'Actual inputs');
    $r=choose($s,$t,$r,101,$p,'es');verify($r,1,$p,'not_triggered');
    check($transport->requests===[],'Send on first step');
    $before=snapshot($db);$en=$s->read($t,'en');
    check($en['state']===$r['state']&&$en['revision']===$r['revision']&&$s->start($t,$r['workspaceId'],'es')===$r&&snapshot($db)===$before,'Invariant read/start');
    // Fault injected before committing the actual terminal result: no POST.
    $bad=new WebhookLabService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'),fn()=>new Delivery($transport));
    try{choose($bad,$t,$r,201,$q);throw new LogicException('Rollback missing');}catch(RuntimeException $e){check($e->getMessage()==='injected rollback','Unexpected rollback fault');}
    check(snapshot($db)===$before&&$transport->requests===[],'Terminal rollback sent webhook');
    $prior=$r;$r=choose($s,$t,$r,201,$q);
    verify($r,2,$p+$q,'received');
    check(count($transport->requests)===1&&count($transport->responses)===1&&$transport->requests[0]->body===$r['delivery']['receivedBody']&&$transport->responses[0]->body===$r['delivery']['receivedBody'],'Real HTTP exact bytes');
    check($r['delivery']['request']['url']===Delivery::URL&&$r['delivery']['request']['method']==='POST'&&$r['delivery']['request']['contentType']==='application/json','HTTP boundary');
    $before=snapshot($db);$reopen=new WebhookLabService($dir,$root,newDelivery:fn()=>new Delivery($transport));
    $es=$reopen->read($t,'es');check($es['state']===$r['state']&&$es['delivery']===$r['delivery']&&$es['revision']===$r['revision'],'Stored receipt across locale');
    check($reopen->start($t,$r['workspaceId'],'en')===$r,'Idempotent terminal start');
    reject(fn()=>choose($s,$t,$prior,201,$q),409,'stale_revision');
    reject(fn()=>choose($s,$t,$r,201,$q),409,'run_terminal');
    check(count($transport->requests)===1&&snapshot($db)===$before,'Replay or mutation');
    echo "A03_REAL_HTTP_TERMINAL_POST_AFTER_COMMIT_EXACT_BYTES_PASS\n";
    echo "A03_ROLLBACK_READ_LOCALE_STALE_NO_REPLAY_PASS\n";
    [$other,$b]=run($s);verify($b,0,[],'not_triggered');
    reject(fn()=>$s->choose($other,$b['workspaceId'],$r['runId'],$r['revision'],101,'en',$p),404,'run_not_found');
    $new=resetRun($s,$t,$r);verify($new,0,[],'not_triggered');check($new['runId']!==$r['runId']&&$s->read($other,'en')===$b,'Reset isolation');
    foreach([['product'=>'wrong','quantity'=>4],['product'=>'monitor-27','quantity'=>0],['product'=>'monitor-27','quantity'=>101],['product'=>'monitor-27','quantity'=>'4'],['product'=>'monitor-27','quantity'=>4,'url'=>'http://other'],['product'=>'monitor-27']] as $v)reject(fn()=>choose($s,$t,$new,101,$v),400,'invalid_product_details');
    reject(fn()=>choose($s,$t,$new,201,$q),400,'invalid_edge');
    $new=choose($s,$t,$new,101,['product'=>'mouse','quantity'=>100]);
    foreach([['warehouse'=>'bad','priority'=>'urgent'],['warehouse'=>'valencia','priority'=>'high'],['warehouse'=>'madrid','priority'=>'standard','product'=>'keyboard']] as $v)reject(fn()=>choose($s,$t,$new,201,$v),400,'invalid_dispatch_details');
    check(count($transport->requests)===1,'Invalid inputs sent webhook');
    echo "A03_VALIDATION_OWNERSHIP_AND_RESET_PASS\n";
    foreach(['http'=>'rejected','timeout'=>'unconfirmed','mismatch'=>'unconfirmed'] as $fault=>$status){
        $tr=new ObservedTransport($db,$fault);
        $f=new WebhookLabService($dir,$root,newDelivery:fn()=>new Delivery($tr));
        [$ft,$fr]=run($f);$fr=choose($f,$ft,$fr,101,$p);$fr=choose($f,$ft,$fr,201,$q);
        verify($fr,2,$p+$q,$status);
        check($fr['delivery']['attemptsObserved']===1&&$fr['delivery']['receivedBody']===null&&count($tr->requests)===1,'False receipt or retry');
        check($f->read($ft,'en')===$fr&&count($tr->requests)===1,'Failure read retried');
        if($fault==='http')check($fr['delivery']['httpStatus']===503,'HTTP status');
        if($fault==='timeout')check($fr['delivery']['httpStatus']===null,'Timeout status');
        if($fault==='mismatch')check($fr['delivery']['httpStatus']===200,'Mismatch status');
    }
    echo "A03_DELIVERY_REJECT_TIMEOUT_MISMATCH_NO_ROLLBACK_OR_RETRY_PASS\n";
    // Re-open the unconfirmed durable state from the window after commit/before
    // publication. Never synthesize a receipt or resend on resume.
    $hash=hash('sha256',$t);$row=$db->query("SELECT * FROM webhook_lab_runs WHERE owner_hash=".$db->quote($hash))->fetch(PDO::FETCH_ASSOC);
    $stmt=$db->prepare('UPDATE webhook_lab_runs SET definition_digest=?,state_json=?,revision=?,delivery_json=?,delivery_digest=? WHERE owner_hash=?');
    $stmt->execute([str_repeat('a',64),$row['state_json'],$row['revision'],$row['delivery_json'],$row['delivery_digest'],$hash]);
    reject(fn()=>$s->read($t,'en'),503,'definition_changed');
    $stmt->execute([$row['definition_digest'],'{}',$row['revision'],$row['delivery_json'],$row['delivery_digest'],$hash]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    $stmt->execute([$row['definition_digest'],$row['state_json'],$row['revision'],'{}',$row['delivery_digest'],$hash]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    $stmt->execute([$row['definition_digest'],$row['state_json'],$row['revision'],$row['delivery_json'],$row['delivery_digest'],$hash]);
    check($s->read($t,'en')===$new,'Restored row');
    $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,$hash]);
    reject(fn()=>$s->read($t,'en'),409,'workspace_required');
    check($s->workspace($t)['workspace']['workspaceId']!==$new['workspaceId'],'Expired owner');
    echo "A03_CORRUPTION_DEFINITION_EXPIRY_PASS\nA03_SERVICE_GATE_PASS\n";
}finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);}
