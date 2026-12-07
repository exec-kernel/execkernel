<?php
declare(strict_types=1);
// Exercise the exact pinned SDK and the B02 BFF in a disposable database.
$root = getenv('B02_TEST_ROOT') ?: '/app/labels-metadata';
require getenv('B02_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
require (getenv('B02_TEST_SHARED') ?: $root.'/shared').'/VisitorStore.php';
require (getenv('B02_TEST_SRC') ?: $root.'/src').'/LabelsMetadataService.php';
use Showcase\LabelsMetadata\{LabelsMetadataService, Problem};
use Composer\InstalledVersions;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

function check(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
function reject(callable $fn,int $status,string $error,?string $ekCode=null):void {
    try { $fn(); } catch (Problem $e) {
        check($e->status===$status && $e->error===$error && ($ekCode===null || $e->ekCode===$ekCode), 'Unexpected rejection '.$e->status.' '.$e->error.' '.$e->ekCode); return;
    }
    throw new RuntimeException('Missing rejection '.$error);
}
function fault(callable $fn):void {
    try { $fn(); } catch (RuntimeException $e) { check($e->getMessage()==='injected rollback','Wrong fault: '.$e->getMessage());return; }
    throw new RuntimeException('Fault not injected');
}
function semantic(array $r):array {
    unset($r['lang']);
    $r['payload']=array_intersect_key($r['payload'],array_flip(['nodeId','type','edges','outputs']));
    foreach($r['payload']['edges'] as &$e) unset($e['labels']);
    unset($e);
    return $r;
}
function state(array $r,int $node,array $nodes,array $edges,array $available):void {
    check($r['state']['nodeId']===$node && $r['payload']['nodeId']===$node,'Current node');
    check($r['state']['history']['nodes']===$nodes && $r['state']['history']['edges']===$edges && $r['state']['history']['overflow_policy']==='preserve' && $r['state']['context']===[],'Real history/context');
    check($r['state']['isTerminal']===($node===90) && $r['payload']['type']===($node===90?'terminal':'node'),'Terminal state');
    check(array_column($r['payload']['edges'],'id')===$available && $r['payload']['outputs']===[],'Actual outgoing edges and no outputs');
    foreach($r['payload']['edges'] as $e) check($e['availability']==='available' && $e['enabled']===true,'Actual availability');
}
function presentation(array $r,array $raw,string $lang):void {
    check($r['lang']===$lang,'SDK effective locale');
    $p=$r['payload'];
    $m=array_values(array_filter($raw['metadata'],fn($m)=>$m['node_id']===$p['nodeId']&&$m['lang']===$lang));
    check(count($m)===1,'One node metadata row');
    foreach(['title','subtitle','description','extras'] as $field)check($p[$field]===$m[0][$field],'Actual SDK node '.$field);
    foreach($p['edges'] as $e){
        $l=array_values(array_filter($raw['labels'],fn($l)=>$l['edge_id']===$e['id']&&$l['lang']===$lang));
        check(count($l)===1&&count($e['labels'])===1,'Single resolved edge label');
        foreach(['text','description','extras'] as $field)check($e['labels'][0][$field]===$l[0][$field],'Actual SDK label '.$field);
    }
}
function dbSnapshot(PDO $db):array {
    return [$db->query('SELECT * FROM visitors ORDER BY token_hash')->fetchAll(PDO::FETCH_ASSOC),
      $db->query('SELECT * FROM metadata_runs ORDER BY owner_hash')->fetchAll(PDO::FETCH_ASSOC)];
}
$expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
$dir=sys_get_temp_dir().'/b02-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
    $s=new LabelsMetadataService($dir,$root);
    $d=$s->definition();
    check($d['rootNodeId']===10 && $d['nodes']===[['id'=>10,'isTerminal'=>false],['id'=>20,'isTerminal'=>false],['id'=>90,'isTerminal'=>true]],'Topology nodes');
    check($d['edges']===[['id'=>101,'fromNode'=>10,'toNode'=>20],['id'=>102,'fromNode'=>10,'toNode'=>90],['id'=>201,'fromNode'=>20,'toNode'=>90]],'Topology edges');
    $raw=json_decode(file_get_contents($root.'/graphs/labels-metadata.v1.json'),true,64,JSON_THROW_ON_ERROR);
    check($raw['graph_id']===62102&&$raw['strict_validation']===true&&$raw['allowed_langs']===['en','es'],'Pinned fixture');
    check(empty($raw['conditions'])&&empty($raw['outputs']),'No extra features');
    $metadata=array_map(fn($m)=>['nodeId'=>$m['node_id'],'lang'=>$m['lang'],'title'=>$m['title'],'subtitle'=>$m['subtitle'],'description'=>$m['description'],'extras'=>$m['extras']],$raw['metadata']);
    $labels=array_map(fn($l)=>['edgeId'=>$l['edge_id'],'lang'=>$l['lang'],'text'=>$l['text'],'description'=>$l['description'],'extras'=>$l['extras']],$raw['labels']);
    check(count($metadata)===6&&count($labels)===6&&$d['metadata']===$metadata&&$d['labels']===$labels,'Actual definition projection');
    $source=$s->source();
    check($source['json']===file_get_contents($root.'/graphs/labels-metadata.v1.json'),'Exact loaded JSON');
    check($source['graphCode']===$d['graphCode']&&$source['graphRevision']===$d['graphRevision']&&$source['checksum']===$d['checksum'],'Source identity');
    $rt=(new SchemaImporter())->importDsl($source['dsl']);
    check(GraphChecksumCalculator::calculate($rt)===$d['checksum']&&(new FlowDslExporter())->export($rt)===$source['dsl'],'Canonical DSL roundtrip');
    // Compare every presentation field in the imported definition, not just its checksum.
    foreach($metadata as $m){
        $v=$rt->metadataByNode[$m['nodeId']][$m['lang']];
        foreach(['title','subtitle','description','extras'] as $field)check($v->$field===$m[$field],'Roundtrip metadata '.$field);
    }
    foreach($labels as $l){
        $v=$rt->labelsByEdge[$l['edgeId']][$l['lang']];
        foreach(['text','description','extras'] as $field)check($v->$field===$l[$field],'Roundtrip label '.$field);
    }
    echo "B02_REAL_SOURCE_AND_FULL_METADATA_DSL_ROUNDTRIP_PASS\n";
    $a=$s->workspace(null);$b=$s->workspace(null);
    $t=$a['token'];$w=$a['workspace']['workspaceId'];$tb=$b['token'];$wb=$b['workspace']['workspaceId'];
    check($t!==$tb&&$w!==$wb,'Isolated visitors');
    reject(fn()=>$s->start(null,$w,'en'),409,'workspace_required');
    reject(fn()=>$s->start($tb,$w,'en'),409,'workspace_changed');
    check($s->read($t,'en')===null,'No prior run');
    $f=new LabelsMetadataService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
    fault(fn()=>$f->start($t,$w,'en'));
    check($s->read($t,'en')===null,'Start rollback');
    $r=$s->start($t,$w,'en');$other=$s->start($tb,$wb,'en');
    $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
    $localeCheck=function(array $r)use(&$s,$db,$t,$w,$raw,$source,$d){
        $before=dbSnapshot($db);
        $lang=$r['lang'];$alternate=$lang==='en'?'es':'en';
        presentation($r,$raw,$lang);
        $other=$s->read($t,$alternate);
        presentation($other,$raw,$alternate);
        check(semantic($r)===semantic($other),'State and available edges invariant');
        check($r['payload']['title']!==$other['payload']['title'],'Presentation really changes');
        check($s->read($t,$lang)===$r&&$s->start($t,$w,$alternate)===$other,'Locale and idempotent entry');
        check($s->definition()===$d&&$s->source()===$source&&dbSnapshot($db)===$before,'Read/locale/source leave persisted rows byte identical');
    };
    state($r,10,[10],[],[101,102]);$localeCheck($r);
    reject(fn()=>$s->choose($tb,$wb,$r['runId'],$r['revision'],101,'en'),404,'run_not_found');
    reject(fn()=>$s->reset($tb,$wb,$r['runId'],$r['revision'],'en'),404,'run_not_found');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],999,'en'),400,'invalid_edge');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],201,'en'),422,'transition_rejected','EK-SEC-NAV-001');
    fault(fn()=>$f->choose($t,$w,$r['runId'],$r['revision'],101,'en'));
    check($s->read($t,'en')===$r,'No partial mutation');
    $seen=[];$visits=[];
    foreach([[102],[101,201]] as $path){
        $nodes=[10];$edges=[];$visits[10]=true;
        $localeCheck($r);
        foreach($path as $i=>$edge){
            $before=$r;$lang=$i===0?'es':'en';
            $r=$s->choose($t,$w,$r['runId'],$r['revision'],$edge,$lang);
            $n=$edge===101?20:90;$nodes[]=$n;$edges[]=$edge;$seen[$edge]=true;$visits[$n]=true;
            state($r,$n,$nodes,$edges,$n===20?[201]:[]);
            check($r['runId']===$before['runId']&&$r['revision']!==$before['revision'],'Real transition');
            reject(fn()=>$s->choose($t,$w,$before['runId'],$before['revision'],$edge,$lang),409,'stale_revision');
            $s=new LabelsMetadataService($dir,$root);
            check($s->read($t,$lang)===$r,'Restore exact state after recreating service');
            $localeCheck($r);
        }
        reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'es'),409,'run_terminal');
        fault(fn()=>$f->reset($t,$w,$r['runId'],$r['revision'],'en'));
        check($s->read($t,$r['lang'])===$r,'Reset rollback');
        $old=$r;$r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
        state($r,10,[10],[],[101,102]);
        check($r['runId']!==$old['runId']&&$r['revision']!==$old['revision']&&$r['workspaceId']===$w,'Atomic reset');
        reject(fn()=>$s->reset($t,$w,$old['runId'],$old['revision'],'en'),404,'run_not_found');
        check($s->read($tb,'en')===$other,'Other visitor unchanged');
        $localeCheck($r);
    }
    $all=array_keys($seen);sort($all);$nodes=array_keys($visits);sort($nodes);
    check($all===[101,102,201]&&$nodes===[10,20,90],'Both complete paths');
    echo "B02_PATHS_PASS 2/2 paths 3/3 nodes 3/3 edges 1/1 terminal\n";
    echo "B02_LOCALE_COMPLETE_PAYLOAD_AND_PERSISTED_INVARIANCE_PASS\n";
    echo "B02_RESTORE_RESET_OWNERSHIP_ROLLBACK_PASS\n";
    $db->prepare('UPDATE metadata_runs SET state_json=? WHERE handle=?')->execute(['{}',$r['runId']]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en'),503,'run_reconciliation_required');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'es');
    $db->prepare('UPDATE metadata_runs SET definition_digest=? WHERE handle=?')->execute([str_repeat('0',64),$r['runId']]);
    reject(fn()=>$s->read($t,'es'),503,'definition_changed');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
    $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,hash('sha256',$t)]);
    reject(fn()=>$s->read($t,'en'),409,'workspace_required');
    $new=$s->workspace($t);
    check($new['created']&&$new['workspace']['workspaceId']!==$w,'Expiry replaced');
    check((int)$db->query('SELECT COUNT(*) FROM metadata_runs')->fetchColumn()===1&&$s->read($tb,'en')===$other,'Expiry cascades owned run only');
    echo "B02_CORRUPTION_DEFINITION_EXPIRY_PASS\nB02_SERVICE_GATE_PASS\n";
} finally {
    unset($localeCheck,$db,$s,$f);
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);
}
