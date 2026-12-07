<?php
declare(strict_types=1);
$root = getenv('B04_TEST_ROOT') ?: '/app/context-conditions';
require getenv('B04_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
require (getenv('B04_TEST_SHARED') ?: $root.'/shared').'/VisitorStore.php';
require (getenv('B04_TEST_SRC') ?: $root.'/src').'/ContextConditionsService.php';
use Showcase\ContextConditions\{ContextConditionsService, Problem};
use Composer\InstalledVersions;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

function check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn,int $status,string $error,?string $code=null):void{
 try{$fn();}catch(Problem $e){check($e->status===$status&&$e->error===$error&&($code===null||$e->ekCode===$code),'Unexpected rejection '.$e->status.' '.$e->error.' '.$e->ekCode);return;}
 throw new RuntimeException('Missing rejection '.$error);
}
function fault(callable $fn):void{
 try{$fn();}catch(RuntimeException $e){check($e->getMessage()==='injected rollback','Wrong fault: '.$e->getMessage());return;}
 throw new RuntimeException('Fault not injected');
}
function ctx(int $score=0,bool $bonus=false):array{return ['score'=>$score,'bonus'=>$bonus];}
function dbSnapshot(PDO $db):array{
 return [$db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
 $db->query('SELECT * FROM condition_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)];
}
function state(array $r,int $node,array $context):void{
 $terminal=$node!==10;
 check($r['state']['nodeId']===$node&&$r['payload']['nodeId']===$node,'Node');
 check($r['state']['history']['nodes']===($terminal?[10,$node]:[10])&&$r['state']['history']['edges']===($terminal?[$node+11]:[])&&$r['state']['history']['overflow_policy']==='preserve','History');
 check($r['state']['context']===$context,'Committed context');
 check($r['state']['isTerminal']===$terminal&&$r['payload']['type']===($terminal?'terminal':'node')&&$r['payload']['outputs']===[],'Terminal no output');
 check(array_column($r['payload']['edges'],'id')===($terminal?[]:[101,102,103]),'Real outgoing edges');
}
function status(array $r):array{return array_column($r['payload']['edges'],'availability','id');}
function verifyPreview(array $p,array $r,array $candidate,string $lang):void{
 foreach(['workspaceId','runId','revision','graphCode','graphRevision','definitionChecksum'] as $k)check($p[$k]===$r[$k],'Preview identity '.$k);
 check($p['lang']===$lang&&$p['provenance']==='candidate-preview'&&$p['nodeId']===10&&$p['history']===$r['state']['history'],'Preview identity/locale');
 check($p['confirmedContext']===$r['state']['context']&&$p['candidateContext']===$candidate,'Candidate separation');
 // This is a test oracle for the approved three fixed conditions, NOT production logic.
 $score=$candidate['score'];$bonus=$candidate['bonus'];
 $expected=[101=>'available',102=>$score>=10?'available':'blocked',103=>$score>=20&&$bonus?'available':'blocked'];
 check(array_column($p['edges'],'availability','id')===$expected&&array_column($p['observations'],'availability','edgeId')===$expected,'Availability matrix');
 check(array_column($p['edges'],'id')===[101,102,103],'Outgoing edge list');
 check($p['observations'][0]['conditions']===[]&&$p['observations'][0]['blocked']===null,'No conditions on basic route');
 $expectedTraces=[[ ],[$score>=10?'pass':'fail'],$score<20?['fail']:['pass',$bonus?'pass':'fail']];
 foreach($p['observations'] as $i=>$o){
  check($o['allowed']===($expected[$o['edgeId']]==='available'),'Allowed');
  check(array_column($o['conditions'],'result')===$expectedTraces[$i],'Actual condition order and short-circuit');
  if($o['allowed'])check($o['blocked']===null,'No invented reason');
  else{
   $key=$i===2&&$score>=20?'bonus':'score';$op=$key==='bonus'?'==':'>=';$value=$key==='bonus'?true:($i===1?10:20);
   $context=['key'=>$key,'operator'=>$op,'value'=>$value,'actual'=>$candidate[$key],'has_key'=>true];
   check($o['blocked']===['type'=>'condition','rule'=>'context_value','reason'=>'context_value_failed','ek_code'=>'EK-RULE-003','context'=>$context],'Real failed operands');
   $last=end($o['conditions']);
   check($last['context']===$context&&$last['reason']==='context_value_failed'&&$last['ek_code']==='EK-RULE-003','Real diagnostic trace');
   check($p['edges'][$i]['disabled_reason']==='context_value_failed','Real disabled reason');
  }
 }
}
$expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
$dir=sys_get_temp_dir().'/b04-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
 $s=new ContextConditionsService($dir,$root);$d=$s->definition();
 $raw=json_decode(file_get_contents($root.'/graphs/context-conditions.v1.json'),true,64,JSON_THROW_ON_ERROR);
 check($raw['graph_id']===62104&&$raw['strict_validation']===true&&$raw['allowed_langs']===['en','es'],'Pinned fixture');
 check($raw['outputs']===[]&&$d['rootNodeId']===10&&$d['initialContext']===ctx(),'Initial context and scope');
 check($d['nodes']===array_map(fn($id)=>['id'=>$id,'isTerminal'=>$id!==10],[10,90,91,92]),'Topology nodes');
 check($d['edges']===array_map(fn($i)=>['id'=>101+$i,'fromNode'=>10,'toNode'=>90+$i],range(0,2)),'Topology edges');
 $conditions=array_map(fn($c)=>['edgeId'=>$c['edge_id'],'rule'=>$c['rule'],'params'=>$c['params']],$raw['conditions']);
 check($d['conditions']===$conditions&&count($conditions)===3&&count($d['labels'])===6&&count($d['metadata'])===8,'Exact declarations');
 $src=$s->source();check($src['json']===file_get_contents($root.'/graphs/context-conditions.v1.json'),'Exact JSON');
 check($src['graphCode']===$d['graphCode']&&$src['graphRevision']===$d['graphRevision']&&$src['checksum']===$d['checksum'],'Source identity');
 $rt=(new SchemaImporter())->importDsl($src['dsl']);
 check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$src['dsl'],'Canonical roundtrip');
 $actual=[];foreach($rt->conditionsByEdge as $id=>$list)foreach($list as $c)$actual[]=['edgeId'=>$id]+$c->toArray();
 check($actual===$conditions,'Condition parameters/types and evaluation order survive DSL');
 echo "B04_REAL_SOURCE_AND_CONDITIONS_DSL_ROUNDTRIP_PASS\n";
 $a=$s->workspace(null);$b=$s->workspace(null);
 $t=$a['token'];$w=$a['workspace']['workspaceId'];$tb=$b['token'];$wb=$b['workspace']['workspaceId'];
 check($t!==$tb&&$w!==$wb,'Visitor isolation');
 reject(fn()=>$s->start(null,$w,'en'),409,'workspace_required');
 reject(fn()=>$s->start($tb,$w,'en'),409,'workspace_changed');
 $f=new ContextConditionsService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
 fault(fn()=>$f->start($t,$w,'en'));check($s->read($t,'en')===null,'Start rollback');
 $r=$s->start($t,$w,'en');$other=$s->start($tb,$wb,'es');
 state($r,10,ctx());
 check(status($r)===[101=>'available',102=>'blocked',103=>'blocked'],'Committed root availability');
 $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
 $before=dbSnapshot($db);
 $n=0;
 foreach(range(0,30) as $score)foreach([false,true] as $bonus){
  $candidate=ctx($score,$bonus);
  $en=$s->preview($t,$w,$r['runId'],$r['revision'],'en',$candidate);
  $es=$s->preview($t,$w,$r['runId'],$r['revision'],'es',$candidate);
  verifyPreview($en,$r,$candidate,'en');verifyPreview($es,$r,$candidate,'es');
  check($en['observations']===$es['observations'],'Diagnostic locale invariant');
  check($en['edges'][0]['labels'][0]['text']!==$es['edges'][0]['labels'][0]['text'],'Real localized labels');
  check($s->read($t,'en')===$r&&dbSnapshot($db)===$before,'Preview never commits or changes visitor row');
  $n+=2;
 }
 check($n===124,'All combinations in both languages');
 echo "B04_CANDIDATE_MATRIX_PASS 62/62 contexts 124/124 locale previews\nB04_PREVIEW_SHORT_CIRCUIT_AND_SQLITE_INVARIANCE_PASS\n";
 // Inputs are checked before reaching the evaluator; no type coercion or extra keys.
 foreach([[],['score'=>10],['score'=>10,'bonus'=>'true'],['score'=>'10','bonus'=>true],['score'=>10.0,'bonus'=>true],ctx(-1),ctx(31),['score'=>true,'bonus'=>false],['score'=>10,'bonus'=>null],ctx(10)+['x'=>1]] as $bad){
  reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',$bad),400,'invalid_candidate');
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en',$bad),400,'invalid_candidate');
 }
 reject(fn()=>$s->preview($tb,$wb,$r['runId'],$r['revision'],'en',ctx(30,true)),404,'run_not_found');
 reject(fn()=>$s->preview($tb,$w,$r['runId'],$r['revision'],'en',ctx()),409,'workspace_changed');
 reject(fn()=>$s->preview($t,$w,$r['runId'],str_repeat('0',64),'en',ctx()),409,'stale_revision');
 reject(fn()=>$s->choose($tb,$wb,$r['runId'],$r['revision'],101,'en',ctx()),404,'run_not_found');
 reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],999,'en',ctx()),400,'invalid_edge');
 foreach([[102,ctx(9,true)],[103,ctx(19,true)],[103,ctx(20,false)]] as [$edge,$candidate]){
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],$edge,'en',$candidate),422,'transition_rejected','EK-SEC-NAV-002');
  check($s->read($t,'en')===$r&&dbSnapshot($db)===$before,'Real rejected candidate leaves no trace in SQLite');
 }
 // A successful preview is not a permission token. A different candidate is re-evaluated.
 $preview=$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx(30,true));
 reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],103,'en',ctx(30,false)),422,'transition_rejected','EK-SEC-NAV-002');
 fault(fn()=>$f->choose($t,$w,$r['runId'],$r['revision'],103,'en',ctx(30,true)));
 check(dbSnapshot($db)===$before&&$s->read($t,'en')===$r,'Commit rollback');
 foreach([[101,ctx(30,true)],[102,ctx(10,false)],[103,ctx(20,true)]] as [$edge,$candidate]){
  $old=$r;$preview=$s->preview($t,$w,$r['runId'],$r['revision'],'en',$candidate);
  $r=$s->choose($t,$w,$r['runId'],$r['revision'],$edge,'en',$candidate);
  state($r,$edge-11,$candidate);check($r['runId']===$old['runId']&&$r['revision']!==$old['revision'],'Actual transition and committed candidate');
  reject(fn()=>$s->preview($t,$w,$old['runId'],$old['revision'],'en',$candidate),409,'stale_revision');
  reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',$candidate),409,'run_terminal');
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en',ctx()),409,'run_terminal');
  $s=new ContextConditionsService($dir,$root);check($s->read($t,'en')===$r,'Restore committed candidate');
  $es=$s->read($t,'es');check($es['state']===$r['state']&&$es['revision']===$r['revision']&&$es['payload']['title']!==$r['payload']['title'],'Terminal locale invariant');
  $snapshot=dbSnapshot($db);fault(fn()=>$f->reset($t,$w,$r['runId'],$r['revision'],'en'));check(dbSnapshot($db)===$snapshot,'Reset rollback');
  $old=$r;$r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');state($r,10,ctx());
  check($r['runId']!==$old['runId']&&$r['revision']!==$old['revision']&&$r['workspaceId']===$w,'Atomic reset');
  reject(fn()=>$s->preview($t,$w,$old['runId'],$old['revision'],'en',ctx()),404,'run_not_found');
  check($s->read($tb,'es')===$other,'Other visitor unchanged');
 }
 echo "B04_THREE_PATHS_AND_REAL_REJECTION_PASS\nB04_RESTORE_RESET_OWNERSHIP_ROLLBACK_PASS\n";
 $db->prepare('UPDATE condition_runs SET state_json=? WHERE handle=?')->execute(['{}',$r['runId']]);
 reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx()),503,'run_reconciliation_required');
 reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en',ctx()),503,'run_reconciliation_required');
 $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
 $db->prepare('UPDATE condition_runs SET definition_digest=? WHERE handle=?')->execute([str_repeat('0',64),$r['runId']]);
 reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx()),503,'definition_changed');
 $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
 $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,hash('sha256',$t)]);
 reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx()),409,'workspace_required');
 $new=$s->workspace($t);check($new['created']&&$new['workspace']['workspaceId']!==$w,'Expiry replacement');
 check((int)$db->query('SELECT COUNT(*) FROM condition_runs')->fetchColumn()===1&&$s->read($tb,'es')===$other,'Expiry cascade only owned run');
 echo "B04_CORRUPTION_DEFINITION_EXPIRY_PASS\nB04_SERVICE_GATE_PASS\n";
}finally{
 unset($db,$s,$f);foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);
}
