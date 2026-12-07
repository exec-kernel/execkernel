<?php
declare(strict_types=1);
$root=getenv('A02_TEST_ROOT')?:'/app/chart-lab';
require getenv('A02_TEST_AUTOLOAD')?:$root.'/vendor/autoload.php';
require (getenv('A02_TEST_SHARED')?:$root.'/shared').'/VisitorStore.php';
$src=getenv('A02_TEST_SRC')?:$root.'/src';
foreach(['ChartPayloadHook','ChartPlugin','PluginRegistration','ChartLabService'] as $name) require $src.'/'.$name.'.php';

use Showcase\ChartLab\{ChartLabService,ChartPayloadHook,ChartPlugin,PluginRegistration,Problem};
use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;

function check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn,int $status,string $error):void {
 try{$fn();}catch(Problem $e){check($e->status===$status&&$e->error===$error,'Wrong rejection '.$e->status.' '.$e->error);return;}
 throw new RuntimeException('Missing rejection '.$error);
}
function snapshot(PDO $db):array{return [
 $db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
 $db->query('SELECT * FROM chart_lab_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)
];}
function choose(ChartLabService $s,string $token,array $r,int $edge,int $q,string $lang='en'):array{
 return $s->choose($token,$r['workspaceId'],$r['runId'],$r['revision'],$edge,$lang,$q);
}
function resetRun(ChartLabService $s,string $token,array $r,string $mode,string $lang='en'):array{
 return $s->reset($token,$r['workspaceId'],$r['runId'],$r['revision'],$lang,$mode);
}
function expectedContext(array $values):array{
 return ['dataset'=>'production']+array_combine(array_slice(ChartPayloadHook::KEYS,0,count($values)),$values);
}
function verify(array $r,string $mode,array $values,string $lang):void{
 $count=count($values);$nodes=[10,20,30,40,90];$edges=[101,201,301,401];$node=$nodes[$count];
 check($r['mode']===$mode&&$r['lang']===$lang,'Mode/locale');
 check($r['state']['nodeId']===$node&&$r['state']['isTerminal']===($count===4),'Node');
 check($r['state']['history']['nodes']===array_slice($nodes,0,$count+1)&&$r['state']['history']['edges']===array_slice($edges,0,$count),'History');
 check($r['state']['context']===expectedContext($values),'Context');
 check($r['payload']['nodeId']===$node&&$r['payload']['outputs']===[],'Output');
 $extras=$r['payload']['extras']??[];
 check(array_key_exists('chart',$extras)===($mode==='plugin'),'Chart presence');
 if($count<4){
  check(count($r['payload']['edges'])===1&&$r['payload']['edges'][0]['id']===$edges[$count]&&$r['payload']['edges'][0]['enabled']===true&&$r['payload']['edges'][0]['availability']==='available','Actual edge');
  check($extras['inputs'][0]===['key'=>ChartPayloadHook::KEYS[$count],'type'=>'number','min'=>0,'max'=>1000,'step'=>1,'label'=>$lang==='en'?'Units produced':'Unidades producidas'],'Actual input declaration');
 }else check($r['payload']['edges']===[]&&!isset($extras['inputs']),'Terminal input absent');
 if($mode==='plugin'){
  $c=$extras['chart'];$total=array_sum($values);
  check($c['schema']==='chart-lab.v1'&&$c['unit']==='units'&&$c['complete']===($count===4),'Chart declaration');
  check($c['statistics']['count']===$count&&$c['statistics']['total']===$total&&$c['statistics']['average']===($count===0?null:round($total/$count,2))&&$c['statistics']['max']===($count===0?null:max($values)),'Statistics');
  check(count($c['series'])===$count,'Series length');
  foreach($values as $i=>$q)check($c['series'][$i]===['department'=>chr(65+$i),'quantity'=>$q,'sharePercent'=>$total===0?null:round(100*$q/$total,2)],'Series values');
 }
}
$dir=sys_get_temp_dir().'/chart-lab-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
 $expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
 check((new PerformanceBudget())->customRuleMaxMs===null,'No implicit custom rule budget');
 $s=new ChartLabService($dir,$root);$db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
 $d=$s->definition();$source=$s->source();
 check($d['graphCode']==='chart-lab'&&$d['rootNodeId']===10&&$d['conditions']===[],'Definition');
 check(array_column($d['nodes'],'id')===[10,20,30,40,90]&&array_column($d['edges'],'id')===[101,201,301,401],'Topology');
 check($source['json']===file_get_contents($root.'/graphs/chart-lab.v1.json'),'Exact fixture');
 check($source['files']===PluginRegistration::sources(),'Exact sources');
 check($source['extensionChecksum']===hash('sha256',json_encode($source['files'],JSON_THROW_ON_ERROR)),'Extension identity');
 $rt=(new SchemaImporter(strict:true))->importDsl($source['dsl']);
 check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$source['dsl'],'Canonical roundtrip');
 $registry=PluginRegistration::registry();
 check($registry->outputHooks()===[ChartPayloadHook::class]&&count($registry->manifests())===1,'Real registration');
 check($registry->rules()===[]&&$registry->listeners()===[]&&$registry->validators()===[],'No unrelated capabilities');
 $registry->seal();check($registry->isSealed(),'Sealed registry');
 try{$registry->registerPluginFromManifest($src.'/chart-plugin.json',new ChartPlugin());throw new RuntimeException('Unsealed registry');}catch(LogicException){}
 echo "A02_REAL_REGISTRY_AND_SOURCE_ROUNDTRIP_PASS\n";
 $sets=[[120,280,190,260],[0,0,0,0],[0,1000,1,999],[1,1,1,0]];
 $n=0;
 foreach($sets as $set) {
  $runs=[];$tokens=[];
  foreach(['base','plugin'] as $mode){
   $w=$s->workspace(null);$token=$w['token'];$id=$w['workspace']['workspaceId'];$tokens[$mode]=$token;
   check($s->read($token,'en')===null,'Empty run');
   $r=$s->start($token,$id,'en',$mode);$values=[];
   verify($r,$mode,$values,'en');$runs[$mode][]=$r;$n++;
   foreach($set as $i=>$q){
    $previous=$r;$values[]=$q;
    $r=choose($s,$token,$r,($i+1)*100+1,$q);verify($r,$mode,$values,'en');
    check($r['runId']===$previous['runId']&&$r['revision']!==$previous['revision'],'Revision');
    $before=snapshot($db);$es=$s->read($token,'es');verify($es,$mode,$values,'es');
    check($es['state']===$r['state']&&$es['revision']===$r['revision'],'Locale invariant');
    check($s->start($token,$id,'en',$mode)===$r&&snapshot($db)===$before,'Idempotent read/start');
    $runs[$mode][]=$r;$n++;
   }
  }
  foreach($runs['base'] as $i=>$b){
   $p=$runs['plugin'][$i];check($b['state']===$p['state'],'Identical execution');
   $x=$p['payload'];unset($x['extras']['chart']);if($x['extras']===[])$x['extras']=null;
   check($x===$b['payload'],'Only actual chart enrichment differs');
  }
  $terminal=$runs['plugin'][4];$before=snapshot($db);
  reject(fn()=>choose($s,$tokens['plugin'],$terminal,401,1),409,'run_terminal');
  reject(fn()=>$s->start($tokens['plugin'],$terminal['workspaceId'],'en','base'),409,'mode_changed');
  check(snapshot($db)===$before,'No mutation');
  $reset=resetRun($s,$tokens['plugin'],$terminal,'base');
  verify($reset,'base',[],'en');
  check($reset['runId']!==$terminal['runId']&&$s->read($tokens['base'],'en')===$runs['base'][4],'Reset isolation');
 }
 echo "A02_REAL_MODE_CONTRAST_AND_CHART_MATRIX_PASS $n snapshots\n";
 $w=$s->workspace(null);$t=$w['token'];$id=$w['workspace']['workspaceId'];
 $r=$s->start($t,$id,'en','plugin');$before=snapshot($db);
 foreach([-1,1001] as $q)reject(fn()=>choose($s,$t,$r,101,$q),400,'invalid_quantity');
 reject(fn()=>choose($s,$t,$r,201,3),400,'invalid_edge');
 reject(fn()=>resetRun($s,$t,$r,'other'),400,'invalid_mode');
 reject(fn()=>$s->choose($t,str_repeat('a',32),$r['runId'],$r['revision'],101,'en',3),409,'workspace_changed');
 $other=$s->workspace(null);reject(fn()=>$s->choose($other['token'],$other['workspace']['workspaceId'],$r['runId'],$r['revision'],101,'en',3),404,'run_not_found');
 $before=snapshot($db);
 $bad=new ChartLabService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
 foreach([fn()=>choose($bad,$t,$r,101,12),fn()=>resetRun($bad,$t,$r,'base')] as $f){
  try{$f();throw new LogicException('Rollback missing');}catch(RuntimeException $e){check($e->getMessage()==='injected rollback','Unexpected fault');}
  check(snapshot($db)===$before,'Rollback');
 }
 $next=choose($s,$t,$r,101,12);reject(fn()=>choose($s,$t,$r,101,13),409,'stale_revision');
 verify($next,'plugin',[12],'en');echo "A02_VALIDATION_OWNERSHIP_REVISION_ROLLBACK_PASS\n";
 $ownerHash=hash('sha256',$t);$row=$db->query("SELECT * FROM chart_lab_runs WHERE owner_hash=".$db->quote($ownerHash))->fetch(PDO::FETCH_ASSOC);
 $update=$db->prepare('UPDATE chart_lab_runs SET mode=?,definition_digest=?,state_json=?,revision=? WHERE owner_hash=?');
 $update->execute(['base',$row['definition_digest'],$row['state_json'],$row['revision'],$ownerHash]);
 reject(fn()=>$s->read($t,'en'),503,'definition_changed');
 $update->execute(['plugin',$row['definition_digest'],'{}',$row['revision'],$ownerHash]);
 reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
 $update->execute(['plugin',$row['definition_digest'],$row['state_json'],$row['revision'],$ownerHash]);
 check($s->read($t,'en')===$next,'Restored row');
 $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,$ownerHash]);
 reject(fn()=>$s->read($t,'en'),409,'workspace_required');
 $fresh=$s->workspace($t);check($fresh['workspace']['workspaceId']!==$id,'Expiry isolation');
 echo "A02_MODE_TAMPER_CORRUPTION_EXPIRY_PASS\nA02_SERVICE_GATE_PASS\n";
}finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);}
