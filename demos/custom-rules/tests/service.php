<?php
declare(strict_types=1);
$root = getenv('A01_TEST_ROOT') ?: '/app/custom-rules';
require getenv('A01_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
require (getenv('A01_TEST_SHARED') ?: $root.'/shared').'/VisitorStore.php';
$srcDir=getenv('A01_TEST_SRC') ?: $root.'/src';
require $srcDir.'/RuleRegistration.php';
require $srcDir.'/CustomRulesService.php';
use Showcase\CustomRules\{CustomRulesService,RuleRegistration,Problem};
use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Loader\{GraphChecksumCalculator,ArrayGraphLoader};
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Client\{ExecKernelLocalAdapter,ExecKernelLocalClient};
use ExecKernel\Exceptions\ExecKernelException as SdkException;

function check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function reject(callable $fn,int $status,string $error,?string $code=null):void{
 try{$fn();}catch(Problem $e){check($e->status===$status&&$e->error===$error&&($code===null||$e->ekCode===$code),'Unexpected rejection '.$e->status.' '.$e->error.' '.$e->ekCode);return;}
 throw new RuntimeException('Missing rejection '.$error);
}
function fault(callable $fn):void{
 try{$fn();}catch(RuntimeException $e){check($e->getMessage()==='injected rollback','Wrong fault: '.$e->getMessage());return;}
 throw new RuntimeException('Fault not injected');
}
function ctx(int $quantity=1):array{return ['quantity'=>$quantity];}
function dbSnapshot(PDO $db):array{
 return [$db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
 $db->query('SELECT * FROM custom_rule_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)];
}
function state(array $r,int $node,array $context):void{
 $terminal=$node!==10;
 check($r['state']['nodeId']===$node&&$r['payload']['nodeId']===$node,'Node');
 check($r['state']['history']['nodes']===($terminal?[10,$node]:[10])&&$r['state']['history']['edges']===($terminal?[$node+11]:[])&&$r['state']['history']['overflow_policy']==='preserve','History');
 check($r['state']['context']===$context,'Committed context');
 check($r['state']['isTerminal']===$terminal&&$r['payload']['type']===($terminal?'terminal':'node')&&$r['payload']['outputs']===[],'Terminal no output');
 check(array_column($r['payload']['edges'],'id')===($terminal?[]:[101,102,103]),'Real outgoing edges');
}
function identity(array $p,array $r,array $candidate,string $lang,string $provenance):void{
 foreach(['workspaceId','runId','revision','graphCode','graphRevision','definitionChecksum','extensionChecksum'] as $k)check($p[$k]===$r[$k],'Identity '.$k);
 check($p['lang']===$lang&&$p['provenance']===$provenance&&$p['nodeId']===10&&$p['history']===$r['state']['history'],'Identity/locale');
 check($p['confirmedContext']===$r['state']['context']&&$p['candidateContext']===$candidate,'Candidate separation');
}
function operands(int $q):array{return ['key'=>'quantity','operator'=>'>=','value'=>6,'actual'=>$q,'has_key'=>true];}
function verifyPreview(array $p,array $r,int $q,string $lang):void{
 identity($p,$r,ctx($q),$lang,'candidate-preview');
 // Oracle in tests only. Preview deliberately never executes the custom rule.
 $expected=[101=>'available',102=>$q>=6?'available':'blocked',103=>$q>=6?'pending':'blocked'];
 check(array_column($p['edges'],'availability','id')===$expected&&array_column($p['observations'],'availability','edgeId')===$expected,'Availability matrix');
 check(array_column($p['edges'],'id')===[101,102,103],'Outgoing edge list');
 check($p['observations'][0]['conditions']===[]&&$p['observations'][0]['blocked']===null,'No conditions on individual route');
 $traces=[[],[$q>=6?'pass':'fail'],$q<6?['fail']:['pass','pending']];
 foreach($p['observations'] as $i=>$o){
  $status=$expected[$o['edgeId']];
  check($o['allowed']===match($status){'available'=>true,'blocked'=>false,'pending'=>null},'Allowed tri-state');
  check($p['edges'][$i]['enabled']===($status!=='blocked'),'Actual SDK enabled');
  check(array_column($o['conditions'],'result')===$traces[$i],'Actual condition order and deferral');
  if($status==='available')check($o['blocked']===null&&$o['pendingReason']===null,'No invented reason');
  elseif($status==='pending')check($o['blocked']===null&&$o['pendingReason']==='evaluation_deferred'&&$o['conditions'][1]===['rule'=>'custom_rule','result'=>'pending'],'True deferred trace');
  else{
   check($o['pendingReason']===null&&$o['blocked']===['type'=>'condition','rule'=>'context_value','reason'=>'context_value_failed','ek_code'=>'EK-RULE-003','context'=>operands($q)],'Real failed operands');
   check($o['conditions'][0]===['rule'=>'context_value','result'=>'fail','reason'=>'context_value_failed','ek_code'=>'EK-RULE-003','context'=>operands($q)],'Real built-in trace');
  }
 }
}
function verifyTrial(array $p,array $r,int $q,string $lang):void{
 identity($p,$r,ctx($q),$lang,'isolated-trial-navigation');
 check($p['edgeId']===103,'Fixed test edge');
 if($q>=6&&$q%6===0){
  check($p['outcome']==='accepted'&&$p['rejection']===null&&$p['observed']===['nodeId'=>92,'context'=>ctx($q),'history'=>['edges'=>[103],'nodes'=>[10,92],'overflow_policy'=>'preserve']],'Actual successful trial navigation');
 }else{
  $rule=$q<6?'context_value':'custom_rule';
  $reason=$q<6?'context_value_failed':'custom_rule_failed';
  $details=$q<6?operands($q):['handler'=>'full_boxes','args'=>['box_size'=>6]];
  check($p['outcome']==='rejected'&&$p['observed']===null&&$p['rejection']===['ekCode'=>'EK-SEC-NAV-002','rule'=>$rule,'reason'=>$reason,'blockedEkCode'=>'EK-RULE-003','details'=>$details],'Real rejected trial diagnostic');
 }
}
$expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
check((new PerformanceBudget())->customRuleMaxMs===null,'No implicit custom rule budget');
$dir=sys_get_temp_dir().'/a01-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
 $s=new CustomRulesService($dir,$root);$d=$s->definition();
 $raw=json_decode(file_get_contents($root.'/graphs/custom-rules.v1.json'),true,64,JSON_THROW_ON_ERROR);
 check($raw['graph_id']===62105&&$raw['strict_validation']===true&&$raw['allowed_langs']===['en','es'],'Pinned fixture');
 check($raw['outputs']===[]&&$d['rootNodeId']===10&&$d['initialContext']===ctx(),'Initial context and scope');
 check($d['nodes']===array_map(fn($id)=>['id'=>$id,'isTerminal'=>$id!==10],[10,90,91,92]),'Topology nodes');
 check($d['edges']===array_map(fn($i)=>['id'=>101+$i,'fromNode'=>10,'toNode'=>90+$i],range(0,2)),'Topology edges');
 $conditions=array_map(fn($c)=>['edgeId'=>$c['edge_id'],'rule'=>$c['rule'],'params'=>$c['params']],$raw['conditions']);
 check($d['conditions']===$conditions&&count($conditions)===3&&count($d['labels'])===6&&count($d['metadata'])===8,'Exact declarations');
 check($d['extension']===['rule'=>'custom_rule','handler'=>'full_boxes','args'=>['box_size'=>6],'driver'=>'FiberTimeoutDriver','execution'=>'trusted-fixed-handler'],'Fixed registration');
 $source=$s->source();check($source['json']===file_get_contents($root.'/graphs/custom-rules.v1.json'),'Exact JSON');
 foreach(['graphCode','graphRevision','checksum','extensionChecksum'] as $key)check($source[$key]===$d[$key],'Source identity');
 check($source['handler']===file_get_contents($srcDir.'/full_boxes.rule')&&$source['registration']===file_get_contents($srcDir.'/RuleRegistration.php'),'Exact executed handler and registration');
 check($d['extensionChecksum']===hash('sha256',json_encode([$source['handler'],$source['registration']],JSON_THROW_ON_ERROR)),'Source extension identity');
 $rt=(new SchemaImporter(strict:true,allowedCustomHandlers:['full_boxes']))->importDsl($source['dsl']);
 check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$source['dsl'],'Canonical roundtrip');
 $actual=[];foreach($rt->conditionsByEdge as $id=>$list)foreach($list as $c)$actual[]=['edgeId'=>$id]+$c->toArray();
 check($actual===$conditions,'Condition parameters/types and evaluation order survive DSL');
 // Real strict allowlist and real runtime registry check. No permissive fallback.
 try{(new ArrayGraphLoader($raw,allowedCustomHandlers:[],compatibilityMode:CompatibilityMode::STRICT))->load('custom-rules');throw new RuntimeException('Unallowed handler loaded');}
 catch(ExecKernel\Exception\InvalidGraphStructureException $e){check($e->ekCode==='EK-SEC-LOD-001'&&($e->context['validation_ek_code']??null)==='EK-GRAPH-041','Allowlist code');}
 $missing=new ExecKernel\Domain\Engine\Rules\CustomRule([],new FiberTimeoutDriver());
 try{$missing->assertHandlerRegistered('full_boxes');throw new RuntimeException('Unknown handler accepted');}
 catch(ExecKernel\Exception\ConditionEvaluationException $e){}
 echo "A01_REAL_SOURCE_REGISTRATION_AND_DSL_ROUNDTRIP_PASS\n";
 $driver=new FiberTimeoutDriver();
 foreach(range(1,24) as $q){
  $result=$driver->execute($source['handler'],['context'=>ctx($q),'args'=>['box_size'=>6],'edge'=>['id'=>103,'from'=>10,'to'=>92],'node'=>['id'=>10]]);
  check($result->errorCode===null&&$result->allowed===($q>=6&&$q%6===0),'Actual driver handler');
 }
 echo "A01_REAL_FIXED_HANDLER_DRIVER_PASS 24/24\n";
 $a=$s->workspace(null);$b=$s->workspace(null);
 $t=$a['token'];$w=$a['workspace']['workspaceId'];$tb=$b['token'];$wb=$b['workspace']['workspaceId'];
 check($t!==$tb&&$w!==$wb,'Visitor isolation');
 reject(fn()=>$s->start(null,$w,'en'),409,'workspace_required');
 reject(fn()=>$s->start($tb,$w,'en'),409,'workspace_changed');
 $f=new CustomRulesService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
 fault(fn()=>$f->start($t,$w,'en'));check($s->read($t,'en')===null,'Start rollback');
 $r=$s->start($t,$w,'en');$other=$s->start($tb,$wb,'es');
 state($r,10,ctx());
 check(array_column($r['payload']['edges'],'availability')===['available','blocked','blocked'],'Committed root availability');
 $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');$before=dbSnapshot($db);
 $n=0;$accepted=0;$rejected=0;
 foreach(range(1,24) as $q){
  $en=$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx($q));
  $es=$s->preview($t,$w,$r['runId'],$r['revision'],'es',ctx($q));
  verifyPreview($en,$r,$q,'en');verifyPreview($es,$r,$q,'es');
  check($en['observations']===$es['observations'],'Diagnostic locale invariant');
  $trialEn=$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx($q));
  $trialEs=$s->trial($t,$w,$r['runId'],$r['revision'],'es',ctx($q));
  verifyTrial($trialEn,$r,$q,'en');verifyTrial($trialEs,$r,$q,'es');
  check($trialEn['outcome']===$trialEs['outcome']&&$trialEn['observed']===$trialEs['observed']&&$trialEn['rejection']===$trialEs['rejection'],'Trial locale invariant');
  check($s->read($t,'en')===$r&&dbSnapshot($db)===$before,'Preview/trial never commits or changes visitor row');
  $n+=2;
  if($trialEn['outcome']==='accepted')$accepted+=2;else$rejected+=2;
 }
 check($n===48&&$accepted===8&&$rejected===40,'Matrix count');
 echo "A01_CANDIDATE_MATRIX_PASS 24/24 quantities 48/48 locale previews\nA01_ISOLATED_TRIAL_MATRIX_PASS 48/48 trials 8 accepted 40 rejected\nA01_DEFERRED_PREVIEW_AND_SQLITE_INVARIANCE_PASS\n";
 foreach([[],['quantity'=>'6'],['quantity'=>6.0],ctx(0),ctx(25),['quantity'=>true],['quantity'=>null],ctx(6)+['box_size'=>3],ctx(6)+['handler'=>'other']] as $bad){
  reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',$bad),400,'invalid_candidate');
  reject(fn()=>$s->trial($t,$w,$r['runId'],$r['revision'],'en',$bad),400,'invalid_candidate');
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en',$bad),400,'invalid_candidate');
 }
 reject(fn()=>$s->trial($tb,$wb,$r['runId'],$r['revision'],'en',ctx(12)),404,'run_not_found');
 reject(fn()=>$s->trial($tb,$w,$r['runId'],$r['revision'],'en',ctx()),409,'workspace_changed');
 reject(fn()=>$s->trial($t,$w,$r['runId'],str_repeat('0',64),'en',ctx()),409,'stale_revision');
 reject(fn()=>$s->choose($tb,$wb,$r['runId'],$r['revision'],101,'en',ctx()),404,'run_not_found');
 reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],999,'en',ctx()),400,'invalid_edge');
 foreach([[102,5],[103,5],[103,10]] as [$edge,$q]){
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],$edge,'en',ctx($q)),422,'transition_rejected','EK-SEC-NAV-002');
  check($s->read($t,'en')===$r&&dbSnapshot($db)===$before,'Real rejected candidate leaves no trace in SQLite');
 }
 $trial=$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx(12));check($trial['outcome']==='accepted','Trial accepts twelve');
 reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],103,'en',ctx(13)),422,'transition_rejected','EK-SEC-NAV-002');
 fault(fn()=>$f->choose($t,$w,$r['runId'],$r['revision'],103,'en',ctx(12)));
 check(dbSnapshot($db)===$before&&$s->read($t,'en')===$r,'Commit rollback');
 foreach([[101,3],[102,10],[103,12]] as [$edge,$q]){
  $old=$r;$r=$s->choose($t,$w,$r['runId'],$r['revision'],$edge,'en',ctx($q));
  state($r,$edge-11,ctx($q));check($r['runId']===$old['runId']&&$r['revision']!==$old['revision'],'Actual transition and committed candidate');
  reject(fn()=>$s->trial($t,$w,$old['runId'],$old['revision'],'en',ctx($q)),409,'stale_revision');
  reject(fn()=>$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx($q)),409,'run_terminal');
  reject(fn()=>$s->preview($t,$w,$r['runId'],$r['revision'],'en',ctx($q)),409,'run_terminal');
  reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en',ctx()),409,'run_terminal');
  $s=new CustomRulesService($dir,$root);check($s->read($t,'en')===$r,'Restore committed candidate');
  $es=$s->read($t,'es');check($es['state']===$r['state']&&$es['revision']===$r['revision']&&$es['payload']['title']!==$r['payload']['title'],'Terminal locale invariant');
  $snapshot=dbSnapshot($db);fault(fn()=>$f->reset($t,$w,$r['runId'],$r['revision'],'en'));check(dbSnapshot($db)===$snapshot,'Reset rollback');
  $old=$r;$r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');state($r,10,ctx());
  check($r['runId']!==$old['runId']&&$r['revision']!==$old['revision']&&$r['workspaceId']===$w,'Atomic reset');
  reject(fn()=>$s->trial($t,$w,$old['runId'],$old['revision'],'en',ctx()),404,'run_not_found');
  check($s->read($tb,'es')===$other,'Other visitor unchanged');
 }
 echo "A01_THREE_PATHS_AND_REAL_REJECTION_PASS\nA01_RESTORE_RESET_OWNERSHIP_ROLLBACK_PASS\n";
 $db->prepare('UPDATE custom_rule_runs SET state_json=? WHERE handle=?')->execute(['{}',$r['runId']]);
 reject(fn()=>$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx()),503,'run_reconciliation_required');
 $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
 $db->prepare('UPDATE custom_rule_runs SET definition_digest=? WHERE handle=?')->execute([str_repeat('0',64),$r['runId']]);
 reject(fn()=>$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx()),503,'definition_changed');
 $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
 $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,hash('sha256',$t)]);
 reject(fn()=>$s->trial($t,$w,$r['runId'],$r['revision'],'en',ctx()),409,'workspace_required');
 $new=$s->workspace($t);check($new['created']&&$new['workspace']['workspaceId']!==$w,'Expiry replacement');
 check((int)$db->query('SELECT COUNT(*) FROM custom_rule_runs')->fetchColumn()===1&&$s->read($tb,'es')===$other,'Expiry cascade only owned run');
 echo "A01_CORRUPTION_DEFINITION_EXTENSION_EXPIRY_PASS\nA01_SERVICE_GATE_PASS\n";
}finally{
 unset($db,$s,$f);foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);
}
