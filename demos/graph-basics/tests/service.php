<?php
declare(strict_types=1);
// Direct RC2 integration in a disposable database; never use the live volume.
$root = getenv('B01_TEST_ROOT') ?: '/app/graph-basics';
require getenv('B01_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
require (getenv('B01_TEST_SHARED') ?: $root.'/shared').'/VisitorStore.php';
require (getenv('B01_TEST_SRC') ?: $root.'/src').'/GraphBasicsService.php';
use Showcase\GraphBasics\{GraphBasicsService, Problem};
use Composer\InstalledVersions;

function check(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function reject(callable $fn,int $status,string $error,?string $ekCode=null):void {
    try { $fn(); } catch (Problem $e) {
        check($e->status===$status && $e->error===$error && ($ekCode===null || $e->ekCode===$ekCode), 'Unexpected rejection: '.$e->status.' '.$e->error.' '.$e->ekCode); return;
    }
    throw new RuntimeException('Missing rejection '.$error);
}
function state(array $r,int $node,array $nodes,array $edges,array $available):void {
    check($r['state']['nodeId']===$node && $r['payload']['nodeId']===$node, 'Current node');
    check($r['state']['history']['nodes']===$nodes && $r['state']['history']['edges']===$edges, 'Real history');
    check($r['state']['isTerminal']===($available===[]) && $r['payload']['type']===($available===[]?'terminal':'node'), 'Terminal state');
    check(array_column($r['payload']['edges'],'id')===$available && $r['payload']['outputs']===[], 'Actual outgoing edges/output');
    foreach($r['payload']['edges'] as $e) check($e['availability']==='available' && $e['enabled']===true,'Actual availability');
}
function fault(callable $fn):void {
    try { $fn(); } catch (RuntimeException $e) { check($e->getMessage()==='injected rollback','Wrong fault: '.$e->getMessage());return; }
    throw new RuntimeException('Fault not injected');
}
$expectedCoreVersion = getenv('SHOWCASE_CORE_VERSION');
check(is_string($expectedCoreVersion) && $expectedCoreVersion !== '' && InstalledVersions::getPrettyVersion('execkernel/execkernel') === $expectedCoreVersion, 'Unexpected installed Core version');
$dir=sys_get_temp_dir().'/b01-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
    $s=new GraphBasicsService($dir,$root);
    $d=$s->definition();
    check($d['rootNodeId']===10 && $d['nodes']===[['id'=>10,'isTerminal'=>false],['id'=>20,'isTerminal'=>false],['id'=>90,'isTerminal'=>true],['id'=>91,'isTerminal'=>true]],'Topology nodes');
    check($d['edges']===[['id'=>101,'fromNode'=>10,'toNode'=>20],['id'=>102,'fromNode'=>10,'toNode'=>91],['id'=>201,'fromNode'=>20,'toNode'=>90],['id'=>202,'fromNode'=>20,'toNode'=>91]],'Topology edges');
    check(count($d['labels'])===8,'Minimal bilingual labels');
    $raw=json_decode(file_get_contents($root.'/graphs/graph-basics.v1.json'),true,64,JSON_THROW_ON_ERROR);
    check(empty($raw['conditions']) && empty($raw['outputs']),'No extra features');
    $source=$s->source();
    check($source['json']===file_get_contents($root.'/graphs/graph-basics.v1.json'),'Exact loaded JSON bytes');
    check($source['graphCode']===$d['graphCode'] && $source['graphRevision']===$d['graphRevision'] && $source['checksum']===$d['checksum'],'Source identity');
    $importer=new \ExecKernel\Infrastructure\Importer\SchemaImporter();
    $exporter=new \ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter();
    $fromDsl=$importer->importDsl($source['dsl']);
    check(\ExecKernel\Infrastructure\Loader\GraphChecksumCalculator::calculate($fromDsl)===$d['checksum'],'Canonical DSL roundtrip checksum');
    check($exporter->export($fromDsl)===$source['dsl'],'Canonical DSL roundtrip text');
    echo "B01_REAL_SOURCE_AND_DSL_ROUNDTRIP_PASS\n";

    $a=$s->workspace(null);$b=$s->workspace(null);
    $t=$a['token'];$w=$a['workspace']['workspaceId'];$tb=$b['token'];$wb=$b['workspace']['workspaceId'];
    check($t!==$tb && $w!==$wb,'Isolated visitors');
    reject(fn()=>$s->start(null,$w,'en'),409,'workspace_required');
    reject(fn()=>$s->start($tb,$w,'en'),409,'workspace_changed');
    check($s->read($t,'en')===null,'No prior run');
    $f=new GraphBasicsService($dir,$root,static fn()=>throw new RuntimeException('injected rollback'));
    fault(fn()=>$f->start($t,$w,'en'));
    check($s->read($t,'en')===null,'Start rollback');
    $r=$s->start($t,$w,'en');$initial=$r;
    state($r,10,[10],[],[101,102]);
    check($s->start($t,$w,'en')===$r,'Idempotent entry');
    check($s->source()===$source && $s->read($t,'en')===$r,'Source read does not mutate run');
    $other=$s->start($tb,$wb,'en');
    reject(fn()=>$s->choose($tb,$wb,$r['runId'],$r['revision'],101,'en'),404,'run_not_found');
    reject(fn()=>$s->reset($tb,$wb,$r['runId'],$r['revision'],'en'),404,'run_not_found');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],999,'en'),400,'invalid_edge');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],201,'en'),422,'transition_rejected','EK-SEC-NAV-001');
    check($s->read($t,'en')===$r,'Rejections do not mutate');
    fault(fn()=>$f->choose($t,$w,$r['runId'],$r['revision'],101,'en'));
    check($s->read($t,'en')===$r,'Choose rollback');
    $seen=[];$terminals=[];
    foreach ([[[102],[10,91]],[[101,201],[10,20,90]],[[101,202],[10,20,91]]] as [$path,$nodes]) {
        state($r,10,[10],[],[101,102]);
        foreach ($path as $i=>$edge) {
            $before=$r;
            $r=$s->choose($t,$w,$r['runId'],$r['revision'],$edge,'en');
            $seen[$edge]=true;$n=$nodes[$i+1];
            state($r,$n,array_slice($nodes,0,$i+2),array_slice($path,0,$i+1),$n===20?[201,202]:[]);
            check($r['revision']!==$before['revision'] && $r['runId']===$before['runId'],'Real advancement');
            reject(fn()=>$s->choose($t,$w,$before['runId'],$before['revision'],$edge,'en'),409,'stale_revision');
            check($s->read($t,'en')===$r,'Stale write did not mutate');
            $s=new GraphBasicsService($dir,$root);
            check($s->read($t,'en')===$r && $s->start($t,$w,'en')===$r,'Restore across service recreation');
            $es=$s->read($t,'es');
            check($es['state']===$r['state'] && $es['revision']===$r['revision'] && $es['runId']===$r['runId'],'Locale does not mutate');
            if ($n===20) check($es['payload']['title']==='Nodo ordinario' && $es['payload']['edges'][0]['labels'][0]['text']==='Ir al terminal 90','Actual SDK ES');
        }
        $terminals[$r['state']['nodeId']]=true;
        reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en'),409,'run_terminal');
        check($s->read($t,'en')===$r,'Terminal immutable');
        fault(fn()=>$f->reset($t,$w,$r['runId'],$r['revision'],'en'));
        check($s->read($t,'en')===$r,'Reset rollback');
        $old=$r;$r=$s->reset($t,$w,$old['runId'],$old['revision'],'en');
        check($r['runId']!==$old['runId'] && $r['revision']!==$old['revision'] && $r['workspaceId']===$w,'Atomic reset');
        reject(fn()=>$s->reset($t,$w,$old['runId'],$old['revision'],'en'),404,'run_not_found');
        check($s->read($tb,'en')===$other,'Other visitor unchanged');
    }
    $edges=array_keys($seen);sort($edges);$ends=array_keys($terminals);sort($ends);
    check($edges===[101,102,201,202] && $ends===[90,91],'All paths');
    echo "B01_PATHS_PASS 3/3 paths 4/4 edges 2/2 terminals\n";
    echo "B01_RESTORE_LOCALE_RESET_ISOLATION_ROLLBACK_PASS\n";
    // Verify corruption fails closed and explicit owned reset can recover.
    $db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
    $db->prepare('UPDATE basics_runs SET state_json=? WHERE handle=?')->execute(['{}',$r['runId']]);
    reject(fn()=>$s->read($t,'en'),503,'run_reconciliation_required');
    reject(fn()=>$s->choose($t,$w,$r['runId'],$r['revision'],101,'en'),503,'run_reconciliation_required');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');state($r,10,[10],[],[101,102]);
    $db->prepare('UPDATE basics_runs SET definition_digest=? WHERE handle=?')->execute([str_repeat('0',64),$r['runId']]);
    reject(fn()=>$s->read($t,'en'),503,'definition_changed');
    $r=$s->reset($t,$w,$r['runId'],$r['revision'],'en');
    $db->prepare('UPDATE visitors SET expires_at=? WHERE token_hash=?')->execute([time()-1,hash('sha256',$t)]);
    reject(fn()=>$s->read($t,'en'),409,'workspace_required');
    $new=$s->workspace($t);
    check($new['created'] && $new['workspace']['workspaceId']!==$w,'Expired workspace replaced');
    check((int)$db->query('SELECT COUNT(*) FROM basics_runs')->fetchColumn()===1 && $s->read($tb,'en')===$other,'Expiry cascades only owned run');
    echo "B01_CORRUPTION_DEFINITION_EXPIRY_PASS\n";
    echo "B01_SERVICE_GATE_PASS\n";
} finally {
    unset($db,$s,$f);
    foreach(glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
