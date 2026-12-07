<?php
declare(strict_types=1);

$root='/app/qr-pass';
require $root.'/vendor/autoload.php';
require $root.'/shared/VisitorStore.php';
foreach(['QrPassType','QrPassPayloadHook','QrPassPlugin','PluginRegistration','QrPassService'] as $name)require $root.'/src/'.$name.'.php';

use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\{FlowEventsDispatcher,PayloadOutputHookInterface,PerformanceBudget,PluginRegistry,RuntimeEventListenerInterface};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,SessionState};
use ExecKernel\Exception\{ExecKernelException,InvalidOutputFormatException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\{SchemaImporter,FlowDsl\FlowDslExporter};
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use Showcase\QrPass\{QrPassType,QrPassPayloadHook,PluginRegistration,QrPassService,Problem};

function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn,int $status,string $error):void{
    try{$fn();}catch(Problem $e){check($e->status===$status&&$e->error===$error,'Wrong rejection '.$e->status.' '.$e->error);return;}
    throw new RuntimeException('Missing rejection '.$error);
}
function rejectFe(callable $fn,string $code):void{
    try{$fn();}catch(ExecKernelException $e){check($e->ekCode===$code,'Unexpected engine code '.$e->ekCode);return;}
    throw new RuntimeException('Missing engine rejection '.$code);
}
function choose(QrPassService $s,string $t,array $r,array $values,string $lang='en',int $edge=101):array{
    return $s->choose($t,$r['workspaceId'],$r['runId'],$r['revision'],$edge,$lang,$values);
}
function resetRun(QrPassService $s,string $t,array $r,string $lang='en'):array{
    return $s->reset($t,$r['workspaceId'],$r['runId'],$r['revision'],$lang);
}
function run(QrPassService $s):array{
    $w=$s->workspace(null);$t=$w['token'];
    check($s->read($t,'en')===null,'Empty workspace');
    return [$t,$s->start($t,$w['workspace']['workspaceId'],'en')];
}
function snapshot(PDO $db):array{return [
    $db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM qr_pass_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)
];}
function verify(array $r,QrPassType $type,?string $name,string $lang):void{
    $terminal=$name!==null;$node=$terminal?90:10;
    check($r['state']['nodeId']===$node&&$r['state']['isTerminal']===$terminal,'Node');
    check($r['state']['history']['nodes']===($terminal?[10,90]:[10])&&$r['state']['history']['edges']===($terminal?[101]:[]),'History');
    check($r['state']['context']===($terminal?['name'=>$name]:[]),'Context');
    check($r['lang']===$lang&&$r['payload']['nodeId']===$node&&$r['payload']['type']===($terminal?'terminal':'node'),'Payload');
    if($terminal){
        check($r['payload']['outputs']===[$type->output($name,$lang)]&&$r['payload']['extras']===null&&$r['payload']['edges']===[],'Actual custom output');
        check(QrPassType::nameFromPath(parse_url($r['payload']['outputs'][0]['url'],PHP_URL_PATH))===$name,'Destination roundtrip');
    }else{
        check($r['payload']['outputs']===[]&&count($r['payload']['edges'])===1&&$r['payload']['edges'][0]['id']===101&&$r['payload']['edges'][0]['availability']==='available','Root payload');
        check($r['payload']['extras']['inputs'][0]['characterClass']==='unicode-letter','Real input declaration');
    }
}
final class Capture implements RuntimeEventListenerInterface
{
    private FlowEventsDispatcher $dispatcher;
    public function subscribe(FlowEventsDispatcher $dispatcher):void{$this->dispatcher=$dispatcher;}
    public function start():void{$this->dispatcher->startCapture();}
    public function stop():array{return array_column($this->dispatcher->stopCapture(),'event');}
}
final class InvalidPassHook implements PayloadOutputHookInterface
{
    public function __construct(private readonly QrPassType $type){}
    public function apply(Graph $graph,SessionState $state,string $lang,array $payload):array{
        if(($payload['type']??null)==='terminal'){
            // The test deliberately constructs a mismatched URL, not a second
            // application output mechanism. The actual engine must reject it.
            $output=$this->type->output('Alice',$lang);
            $output['url']=$this->type->origin.QrPassType::PATH.'Bob';
            $payload['outputs'][]=$output;
        }
        return $payload;
    }
}
$type=new QrPassType(getenv('SHOWCASE_QR_ORIGIN')?:'http://127.0.0.1:14330');
$dir=sys_get_temp_dir().'/qr-pass-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
    check((new PerformanceBudget())->customRuleMaxMs===null,'Budget');
    $valid=['A','Alice','Álvaro','Ñandú','山田','Αλέξανδρος','Юлия',str_repeat('a',30),str_repeat('𐐀',30)];
    $invalid=['','A1','Ana María','-Ana','Ana/',' Ana','Ana ','Ana%20','<script>',"A\n","A\0","A\u{200D}","A\u{0301}",'😀',str_repeat('a',31),str_repeat('𐐀',31),"\xFF",null,4,true,[]];
    foreach($valid as $name){
        check(QrPassType::validName($name),'Valid letter name rejected');
        check(QrPassType::nameFromPath(QrPassType::PATH.rawurlencode($name))===$name,'Canonical Unicode path');
        foreach(['en','es'] as $lang)check($type->validate($type->output($name,$lang)),'Valid output rejected');
    }
    foreach($invalid as $name){
        check(!QrPassType::validName($name),'Invalid name accepted');
        if(is_string($name))check(QrPassType::nameFromPath(QrPassType::PATH.rawurlencode($name))===null,'Invalid path accepted');
    }
    foreach(['%41lice','Alice?x=1','Alice/','%2541lice','%C3%','%2e%2e','%2F','%00','%c3%81lvaro','Álvaro'] as $path)
        check(QrPassType::nameFromPath(QrPassType::PATH.$path)===null,'Noncanonical path accepted');
    foreach(['http://127.0.0.1:14330','https://demo.example','http://[::1]:14330','http://localhost:4330'] as $origin)
        check((new QrPassType($origin))->origin===$origin,'Valid configured origin');
    foreach(['','javascript:alert(1)','//demo.example','https://demo.example/','https://demo.example/x','https://user@demo.example','https://demo.example?x=1','https://demo.example#x','https://demo.example:0','https://demo.example:65536','http://127.1','http://0x7f000001','http://demo.example:00080','http://demo.example\\x'] as $origin){
        try{new QrPassType($origin);throw new LogicException('Invalid origin accepted');}catch(InvalidArgumentException){}
    }
    $o=$type->output('Álvaro','es');
    foreach([array_replace($o,['type'=>'content']),array_replace($o,['url'=>$type->origin.QrPassType::PATH.'Bob']),array_replace($o,['content'=>'Ana Maria']),array_replace($o,['open_behavior'=>'same_tab']),array_replace($o,['node_id'=>10]),array_replace($o,['lang'=>'fr']),$o+['extra'=>'unknown']] as $bad)
        check(!$type->validate($bad),'Invalid output accepted');
    echo "A04_UNICODE_NAME_ORIGIN_AND_OUTPUT_CONTRACT_PASS\n";
    $definition=json_decode(file_get_contents($root.'/graphs/qr-pass.v1.json'),true,64,JSON_THROW_ON_ERROR);
    $g=PluginRegistration::loader($definition,PluginRegistration::registry($type))->load('qr-pass');
    $base=(new ExecKernelFactory())->build(sessionTtlSeconds:PluginRegistration::TTL);
    $baseRoot=$base->start($g,'en',new Context([]),sessionId:'base');
    $baseEnd=$base->choose($g,$baseRoot->state,101,'en',new Context(['name'=>'Álvaro']),sessionId:'base');
    check($baseEnd->payload['outputs']===[],'Base declared no output');
    $registry=PluginRegistration::registry($type);
    check($registry->terminalOutputRegistry()->types()===['redirect','url','content','mixed','qr-pass'],'Actual registry');
    $engine=PluginRegistration::engine($type);
    $rootResult=$engine->start($g,'en',new Context([]),sessionId:'registered');
    $capture=new Capture();$engine->attachRuntimeListener($capture);$capture->start();
    $end=$engine->choose($g,$rootResult->state,101,'en',new Context(['name'=>'Álvaro']),sessionId:'registered');
    $events=$capture->stop();
    check(in_array('engine.transitioned',$events,true)&&in_array('terminal.reached',$events,true),'Real success events');
    check($end->payload['outputs']===[$type->output('Álvaro','en')]&&$end->payload['extras']===null,'Real registered output');
    check($end->state->currentNodeId===$baseEnd->state->currentNodeId&&$end->state->history->toArray()===$baseEnd->state->history->toArray()&&$end->state->context->toArray()===$baseEnd->state->context->toArray(),'Base/extended same path and context');
    foreach([false,true] as $registered){
        $r=new PluginRegistry();
        if($registered){
            $r->addTerminalOutputType(QrPassType::TYPE,fn(array $o)=>$type->validate($o));
            $r->addOutputHook(InvalidPassHook::class,fn()=>new InvalidPassHook($type));
        }else $r->addOutputHook(QrPassPayloadHook::class,fn()=>new QrPassPayloadHook($type));
        $bad=(new ExecKernelFactory())->build(pluginRegistry:$r,sessionTtlSeconds:PluginRegistration::TTL);
        $before=$bad->start($g,'en',new Context([]),sessionId:'invalid')->state;
        $saved=$before->toArray();$capture=new Capture();$bad->attachRuntimeListener($capture);$capture->start();
        rejectFe(fn()=>$bad->choose($g,$before,101,'en',new Context(['name'=>'Álvaro']),sessionId:'invalid'),'EK-OUTPUT-002');
        $events=$capture->stop();
        check(!in_array('engine.transitioned',$events,true)&&!in_array('terminal.reached',$events,true)&&$saved===$before->toArray(),'False success or mutation on invalid output');
    }
    $declared=$definition;$declared['outputs']=[$type->output('Álvaro','es')];
    rejectFe(fn()=>PluginRegistration::loader($declared)->load('qr-pass'),'EK-SEC-LOD-001');
    $loaded=PluginRegistration::loader($declared,PluginRegistration::registry($type))->load('qr-pass');
    check(count($loaded->outputsByNode[90])===1&&$loaded->outputsByNode[90][0]->type===QrPassType::TYPE&&$loaded->outputsByNode[90][0]->content==='Álvaro','Registered declarative type');
    $declared['outputs'][0]['url']=$type->origin.QrPassType::PATH.'Bob';
    rejectFe(fn()=>PluginRegistration::loader($declared,PluginRegistration::registry($type))->load('qr-pass'),'EK-SEC-LOD-001');
    echo "A04_REAL_REGISTRY_HOOK_AND_DECLARATIVE_CONTRAST_PASS\nA04_UNKNOWN_AND_INVALID_OUTPUT_NO_SUCCESS_EVENTS_PASS\n";
    $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
    $s=new QrPassService($dir,$root,$type);
    $d=$s->definition();$src=$s->source();
    check($d['graphCode']==='qr-pass'&&$d['rootNodeId']===10&&array_column($d['nodes'],'id')===[10,90]&&array_column($d['edges'],'id')===[101]&&$d['conditions']===[],'Definition');
    check($d['extension']['terminalOutputType']==='qr-pass'&&$d['extension']['files']===PluginRegistration::FILES&&$d['outputOrigin']===$type->origin,'Extension projection');
    check($src['json']===file_get_contents($root.'/graphs/qr-pass.v1.json')&&$src['files']===PluginRegistration::sources(),'Exact sources');
    check($d['extensionChecksum']===hash('sha256',json_encode($src['files'],JSON_THROW_ON_ERROR)),'Source checksum');
    $rt=(new SchemaImporter(strict:true))->importDsl($src['dsl']);
    check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$src['dsl'],'Real DSL roundtrip');
    echo "A04_FIXED_GRAPH_AND_EXACT_SOURCE_ROUNDTRIP_PASS\n";
    [$t,$r]=run($s);verify($r,$type,null,'en');
    $before=snapshot($db);
    foreach($invalid as $name)reject(fn()=>choose($s,$t,$r,['name'=>$name]),400,'invalid_name');
    reject(fn()=>choose($s,$t,$r,['name'=>'Alice','url'=>'https://example.test/']),400,'invalid_name');
    reject(fn()=>choose($s,$t,$r,[]),400,'invalid_name');
    reject(fn()=>choose($s,$t,$r,['name'=>'Alice'],'en',201),400,'invalid_edge');
    check(snapshot($db)===$before,'Invalid input changed state');
    $bad=new QrPassService($dir,$root,$type,static fn()=>throw new RuntimeException('injected rollback'));
    try{choose($bad,$t,$r,['name'=>'Álvaro']);throw new LogicException('Rollback missing');}catch(RuntimeException $e){check($e->getMessage()==='injected rollback','Unexpected rollback fault');}
    check(snapshot($db)===$before&&$s->read($t,'en')===$r,'Rollback changed state');
    $old=$r;$r=choose($s,$t,$r,['name'=>'Álvaro'],'es');verify($r,$type,'Álvaro','es');
    $before=snapshot($db);
    $reopened=new QrPassService($dir,$root,$type);
    $en=$reopened->read($t,'en');verify($en,$type,'Álvaro','en');
    check($en['state']===$r['state']&&$en['revision']===$r['revision']&&$en['payload']['outputs'][0]['url']===$r['payload']['outputs'][0]['url']&&$reopened->start($t,$r['workspaceId'],'es')===$r&&snapshot($db)===$before,'Reload/start/locale invariant');
    reject(fn()=>choose($s,$t,$old,['name'=>'Alice']),409,'stale_revision');
    reject(fn()=>choose($s,$t,$r,['name'=>'Alice']),409,'run_terminal');
    [$other,$b]=run($s);reject(fn()=>$s->choose($other,$b['workspaceId'],$r['runId'],$r['revision'],101,'en',['name'=>'Bob']),404,'run_not_found');
    $b=choose($s,$other,$b,['name'=>'山田']);verify($b,$type,'山田','en');
    $new=resetRun($s,$t,$r);verify($new,$type,null,'en');check($new['runId']!==$r['runId']&&$s->read($other,'en')===$b,'Reset isolation');
    foreach($valid as $name){
        $new=choose($s,$t,$new,['name'=>$name]);verify($new,$type,$name,'en');
        $new=resetRun($s,$t,$new);
    }
    echo "A04_REAL_NAME_MATRIX_9_PASS\nA04_REVISION_ROLLBACK_OWNERSHIP_LOCALE_RESET_PASS\n";
    $hash=hash('sha256',$t);$q=$db->prepare('SELECT * FROM qr_pass_runs WHERE owner_hash=?');$q->execute([$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $stmt=$db->prepare('UPDATE qr_pass_runs SET definition_digest=?,state_json=?,revision=? WHERE owner_hash=?');
    $stmt->execute([str_repeat('a',64),$row['state_json'],$row['revision'],$hash]);
    reject(fn()=>$s->read($t,'en'),503,'definition_changed');
    $stmt->execute([$row['definition_digest'],'{}',$row['revision'],$hash]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    $stmt->execute([$row['definition_digest'],$row['state_json'],$row['revision'],$hash]);
    $changed=new QrPassService($dir,$root,new QrPassType('https://different.example'));
    reject(fn()=>$changed->read($t,'en'),503,'definition_changed');
    check($s->read($t,'en')===$new,'Restored row');
    $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,$hash]);
    reject(fn()=>$s->read($t,'en'),409,'workspace_required');
    check($s->workspace($t)['workspace']['workspaceId']!==$new['workspaceId'],'Expired owner');
    echo "A04_CORRUPTION_ORIGIN_CHANGE_EXPIRY_PASS\nA04_SERVICE_GATE_PASS\n";
}finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);}
