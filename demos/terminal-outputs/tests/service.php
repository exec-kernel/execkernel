<?php
declare(strict_types=1);
$root = getenv('B03_TEST_ROOT') ?: '/app/terminal-outputs';
require getenv('B03_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
require (getenv('B03_TEST_SHARED') ?: $root.'/shared').'/VisitorStore.php';
require (getenv('B03_TEST_SRC') ?: $root.'/src').'/TerminalOutputsService.php';

use Showcase\TerminalOutputs\{TerminalOutputsService, Problem};
use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\TerminalOutputRegistry;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

function check(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
function reject(callable $fn,int $status,string $error):void {
    try { $fn(); } catch (Problem $e) {check($e->status===$status && $e->error===$error,'Unexpected rejection '.$e->status.' '.$e->error); return;}
    throw new RuntimeException('Missing rejection '.$error);
}
function fault(callable $fn):void {
    try { $fn(); } catch (RuntimeException $e) {check($e->getMessage()==='injected rollback','Wrong fault: '.$e->getMessage());return;}
    throw new RuntimeException('Fault not injected');
}
function outputRow(array $o):array {
    return ['type'=>$o['type'],'url'=>$o['url']??null,'label'=>$o['label']??null,
      'open_behavior'=>$o['open_behavior']??null,'lang'=>$o['lang']??null,'content'=>$o['content']??null];
}
function semantic(array $r):array {
    unset($r['lang']);
    $r['payload']=array_intersect_key($r['payload'],array_flip(['nodeId','type','edges']));
    foreach($r['payload']['edges'] as &$e) unset($e['labels']);
    unset($e);
    return $r;
}
function state(array $r,int $node,?int $edge):void {
    check($r['state']['nodeId']===$node && $r['payload']['nodeId']===$node,'Current node');
    check($r['state']['history']['nodes']===($edge===null?[10]:[10,$node]) &&
        $r['state']['history']['edges']===($edge===null?[]:[$edge]) &&
        $r['state']['history']['overflow_policy']==='preserve' && $r['state']['context']===[],'History/context');
    check($r['state']['isTerminal']===($edge!==null)&&$r['payload']['type']===($edge!==null?'terminal':'node'),'Node role');
    check(array_column($r['payload']['edges'],'id')===($edge===null?[101,102,103,104]:[]),'Real outgoing edges');
    foreach($r['payload']['edges'] as $e)check($e['availability']==='available'&&$e['enabled']===true,'Real availability');
}
function presentation(array $r,array $raw,string $lang):void {
    check($r['lang']===$lang,'SDK effective locale');
    $p=$r['payload'];$node=$r['state']['nodeId'];
    $m=array_values(array_filter($raw['metadata'],fn($m)=>$m['node_id']===$node&&$m['lang']===$lang));
    check(count($m)===1,'Metadata row');
    foreach(['title','subtitle','description','extras'] as $field)check($p[$field]===($m[0][$field]??null),'Actual SDK metadata '.$field);
    foreach($p['edges'] as $e){
        $l=array_values(array_filter($raw['labels'],fn($l)=>$l['edge_id']===$e['id']&&$l['lang']===$lang));
        check(count($l)===1&&count($e['labels'])===1,'Resolved edge label');
        foreach(['text','description','extras'] as $field)check($e['labels'][0][$field]===($l[0][$field]??null),'Actual SDK label '.$field);
    }
    $expected=array_values(array_filter($raw['outputs'],fn($o)=>$o['node_id']===$node&&(!isset($o['lang'])||$o['lang']===$lang)));
    check($p['outputs']===array_map('outputRow',$expected),'Exact effective SDK outputs');
    check(count($p['outputs'])===($node===10?0:1),'Effective output count');
    foreach($p['outputs'] as $o) {
        check(TerminalOutputRegistry::default()->validate($o),'Built-in registry accepts actual row');
        check($o['url']===null||$o['url']==='/terminal-outputs/destination/','Fixed local destination only');
    }
}
function dbSnapshot(PDO $db):array {
    return [$db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM output_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)];
}
$expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
check(TerminalOutputRegistry::default()->types()===['redirect','url','content','mixed'],'Built-in registry');
$dir=sys_get_temp_dir().'/b03-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
    $s=new TerminalOutputsService($dir,$root);$d=$s->definition();
    $raw=json_decode(file_get_contents($root.'/graphs/terminal-outputs.v1.json'),true,64,JSON_THROW_ON_ERROR);
    check($raw['graph_id']===62103&&$raw['strict_validation']===true&&$raw['allowed_langs']===['en','es'],'Pinned fixture');
    check(empty($raw['conditions'])&&$d['rootNodeId']===10,'No conditions');
    check($d['nodes']===array_map(fn($id)=>['id'=>$id,'isTerminal'=>$id!==10],[10,90,91,92,93]),'Five nodes');
    check($d['edges']===array_map(fn($i)=>['id'=>101+$i,'fromNode'=>10,'toNode'=>90+$i],range(0,3)),'Four edges');
    check(count($d['metadata'])===10&&count($d['labels'])===8,'Complete bilingual metadata and labels');
    $declared=array_map(fn($o)=>['nodeId'=>$o['node_id']]+outputRow($o),$raw['outputs']);
    check(count($declared)===7&&$d['outputDefinitions']===$declared,'Exact output declarations');
    $source=$s->source();check($source['json']===file_get_contents($root.'/graphs/terminal-outputs.v1.json'),'Exact JSON');
    check($source['graphCode']===$d['graphCode']&&$source['graphRevision']===$d['graphRevision']&&$source['checksum']===$d['checksum'],'Source identity');
    $rt=(new SchemaImporter())->importDsl($source['dsl']);
    check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$source['dsl'],'Canonical DSL roundtrip');
    $round=[];
    foreach($rt->outputsByNode as $id=>$list)foreach($list as $o)$round[]=['nodeId'=>$id,'type'=>$o->type,'url'=>$o->url,'label'=>$o->label,'open_behavior'=>$o->openBehavior,'lang'=>$o->lang,'content'=>$o->content];
    check($round===$declared,'Every field and neutral output survive roundtrip');
    echo "B03_REAL_SOURCE_AND_OUTPUTS_DSL_ROUNDTRIP_PASS\n";
    $a=$s->workspace(null);$b=$s->workspace(null);
    $t=$a['token'];$w=$a['workspace']['workspaceId'];$tb=$b['token'];$wb=$b['workspace']['workspaceId'];
    check($t!==$tb&&$w!==$wb,'Visitor isolation');
    reject(fn()=>$s->start(null,$w,'en'),409,'workspace_required');
    reject(fn()=>$s->start($tb,$w,'en'),409,'workspace_changed');
    check($s->read($t,'en')===null,'No prior run');
    $f=new TerminalOutputsService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
    fault(fn()=>$f->start($t,$w,'en'));check($s->read($t,'en')===null,'Start rollback');
    $r=$s->start($t,$w,'en');$other=$s->start($tb,$wb,'es');$db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
    $localeCheck=function(array $r)use(&$s,$db,$t,$w,$raw,$source,$d){
        $before=dbSnapshot($db);$lang=$r['lang'];$alternate=$lang==='en'?'es':'en';
        presentation($r,$raw,$lang);
        $next=$s->read($t,$alternate);presentation($next,$raw,$alternate);
        check(semantic($r)===semantic($next),'Locale changes only presentation and output localization');
        check($r['payload']['title']!==$next['payload']['title'],'Metadata translated');
        if($r['state']['nodeId']===91)check($r['payload']['outputs']===$next['payload']['outputs'],'Neutral URL exact across locales');
        check($s->read($t,$lang)===$r&&$s->start($t,$w,$alternate)===$next,'Read/idempotent entry');
        check($s->definition()===$d&&$s->source()===$source&&dbSnapshot($db)===$before,'Locale/source reads leave stored snapshot untouched');
    };
    state($r,10,null);$localeCheck($r);
    reject(fn()=>$s->choose($tb,$wb,$r['runId'],$r['revision'],101,'en'),404,'run_not_found');
    reject(fn()=>$s->reset($tb,$wb,$r['runId'],$r['revision'],'en'),404,'run_not_found');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],999,'en'),400,'invalid_edge');
    fault(fn()=>$f->choose($t,$w,$r['runId'],$r['revision'],101,'en'));check($s->read($t,'en')===$r,'Choose rollback');
    $types=[];
    foreach(range(101,104) as $edge){
        $old=$r;$node=$edge-11;$lang=$edge%2===0?'en':'es';
        $r=$s->choose($t,$w,$r['runId'],$r['revision'],$edge,$lang);state($r,$node,$edge);
        check($r['runId']===$old['runId']&&$r['revision']!==$old['revision'],'Actual transition');
        $types[]=$r['payload']['outputs'][0]['type'];
        reject(fn()=>$s->choose($t,$w,$old['runId'],$old['revision'],$edge,$lang),409,'stale_revision');
        reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,$lang),409,'run_terminal');
        $s=new TerminalOutputsService($dir,$root);check($s->read($t,$lang)===$r,'Restore exact output after recreating service');
        $localeCheck($r);
        fault(fn()=>$f->reset($t,$w,$r['runId'],$r['revision'],'en'));check($s->read($t,$lang)===$r,'Reset rollback');
        $old=$r;$r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');state($r,10,null);
        check($r['payload']['outputs']===[]&&$r['runId']!==$old['runId']&&$r['revision']!==$old['revision']&&$r['workspaceId']===$w,'Atomic reset clears output');
        reject(fn()=>$s->reset($t,$w,$old['runId'],$old['revision'],'en'),404,'run_not_found');
        check($s->read($tb,'es')===$other,'Other visitor unchanged');$localeCheck($r);
    }
    check($types===['redirect','url','content','mixed'],'All four built-in types');
    echo "B03_PATHS_PASS 4/4 paths 5/5 nodes 4/4 edges 4/4 terminals\n";
    echo "B03_EFFECTIVE_OUTPUTS_AND_LOCALE_INVARIANCE_PASS\n";
    echo "B03_RESTORE_RESET_OWNERSHIP_ROLLBACK_PASS\n";
    $db->prepare('UPDATE output_runs SET state_json=? WHERE handle=?')->execute(['{}',$r['runId']]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en'),503,'run_reconciliation_required');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'es');
    $db->prepare('UPDATE output_runs SET definition_digest=? WHERE handle=?')->execute([str_repeat('0',64),$r['runId']]);
    reject(fn()=>$s->read($t,'es'),503,'definition_changed');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
    $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,hash('sha256',$t)]);
    reject(fn()=>$s->read($t,'en'),409,'workspace_required');
    $new=$s->workspace($t);check($new['created']&&$new['workspace']['workspaceId']!==$w,'Expiry replacement');
    check((int)$db->query('SELECT COUNT(*) FROM output_runs')->fetchColumn()===1&&$s->read($tb,'es')===$other,'Expiry cascades only owned run');
    echo "B03_CORRUPTION_DEFINITION_EXPIRY_PASS\nB03_SERVICE_GATE_PASS\n";
}finally{
    unset($localeCheck,$db,$s,$f);
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
}
