<?php
declare(strict_types=1);

// Isolated fault-injection test. No production HTTP fault switches or clock overrides.
$root=getenv('CONFIGURATOR_TEST_ROOT') ?: '/app/product-configurator';
require $root.'/vendor/autoload.php';
require $root.'/shared/VisitorStore.php';
require $root.'/src/CaseService.php';

use Showcase\Configurator\CaseService;
use Showcase\Configurator\Problem;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\Exceptions\ExecKernelException;

function verify(bool $condition,string $description):void{
    if(!$condition)throw new RuntimeException($description);
}
final class FaultStore implements SessionStoreInterface
{
    public ?string $fault=null;
    public function __construct(private readonly SessionStoreInterface $inner){}
    public function save(string $id,SessionState $state):SessionPersistenceResult{
        if($this->fault==='before-save'){$this->fault=null;throw new RuntimeException('Injected before save');}
        $result=$this->inner->save($id,$state);
        if($this->fault==='after-save'){$this->fault=null;throw new RuntimeException('Injected after save');}
        return $result;
    }
    public function load(string $id):?SessionState{return $this->inner->load($id);}
    public function delete(string $id):void{
        if($this->fault==='before-delete'){$this->fault=null;throw new RuntimeException('Injected before delete');}
        $this->inner->delete($id);
        if($this->fault==='after-delete'){$this->fault=null;throw new RuntimeException('Injected after delete');}
    }
}

$dir=sys_get_temp_dir().'/configurator-service-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$store=new FaultStore(new FilesystemSessionStore($dir.'/sessions'));
$now=1700000000;
$clock=static function()use(&$now):int{return $now;};
$graph=$root.'/graphs/product-configurator.v1.json';$fixture=$root.'/fixtures/catalog.v1.json';
$make=static fn()=>new CaseService($dir,$graph,$fixture,$store,$clock);
$s=$make();
$db=new PDO('sqlite:'.$dir.'/workspace.sqlite');
function countRows(PDO $db,string $table):int{return (int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();}
function files(string $dir):int{return count(glob($dir.'/sessions/*.json'));}
function expectFailure(callable $fn):void{
    try{$fn();}
    catch(ExecKernelException|Problem){return;}
    throw new RuntimeException('Expected failure');
}
function expectProblem(callable $fn,int $status,string $error):void{
    try{$fn();}
    catch(Problem $p){verify($p->status===$status&&$p->error===$error,'Unexpected problem '.$p->error);return;}
    throw new RuntimeException('Expected problem '.$error);
}
function run(CaseService $s,callable $fn):mixed{return $s->withLock($fn);}
try{
    $token=run($s,fn($a)=>$a->workspace(null))['token'];
    // Failure before save leaves a durable start intent; next read verifies absence.
    $store->fault='before-save';
    expectFailure(fn()=>run($s,fn($a)=>$a->start($token,'development',100000,'en')));
    verify(countRows($db,'owned_sessions')===1&&files($dir)===0,'Start intent lost before save');
    $s=$make();
    verify(run($s,fn($a)=>$a->get($token,'en'))===null,'Uncommitted case resurrected');
    verify(countRows($db,'owned_sessions')===0&&countRows($db,'configurator_cases')===0,'Uncommitted mapping not reconciled');
    echo "START_BEFORE_SAVE_RECONCILED\n";

    // The SDK save commits but its caller receives an error.
    $store->fault='after-save';
    expectFailure(fn()=>run($s,fn($a)=>$a->start($token,'development',100000,'en')));
    verify(countRows($db,'owned_sessions')===1&&files($dir)===1,'Committed start ownership lost');
    $s=$make();
    $c=run($s,fn($a)=>$a->get($token,'en'));
    verify($c!==null&&$c['state']['nodeId']===10,'Committed start not recovered');
    verify($db->query('SELECT phase FROM configurator_cases')->fetchColumn()==='active','Intent phase not reconciled');
    expectProblem(fn()=>run($s,fn($a)=>$a->start($token,'development',100000,'en')),409,'case_exists');
    echo "START_AFTER_SAVE_RECONCILED\n";

    $store->fault='after-save';
    expectProblem(fn()=>run($s,fn($a)=>$a->next($token,$c['caseId'],$c['revision'],101,'cpu-l4','en')),503,'case_reconciliation_required');
    $s=$make();
    $next=run($s,fn($a)=>$a->get($token,'en'));
    verify($next['state']['nodeId']===1101&&$next['state']['history']['edges']===[101],'Committed transition not recovered');
    expectProblem(fn()=>run($s,fn($a)=>$a->next($token,$c['caseId'],$c['revision'],101,'cpu-l4','en')),409,'stale_revision');
    verify(json_encode(run($s,fn($a)=>$a->get($token,'en')),JSON_THROW_ON_ERROR)===json_encode($next,JSON_THROW_ON_ERROR),'Stale repeat mutated state');
    echo "NEXT_AFTER_SAVE_RECONCILED\n";

    // Failed deletion keeps ownership; a later read can finish the recorded deletion intent.
    $store->fault='before-delete';
    expectFailure(fn()=>run($s,fn($a)=>$a->reset($token)));
    verify(countRows($db,'owned_sessions')===1&&files($dir)===1,'Mapping lost before deletion');
    verify($db->query('SELECT phase FROM configurator_cases')->fetchColumn()==='deleting','Deletion intent missing');
    $s=$make();
    verify(run($s,fn($a)=>$a->get($token,'en'))===null,'Deletion did not reconcile');
    verify(countRows($db,'owned_sessions')===0&&files($dir)===0,'Deletion reconciliation left data');
    echo "DELETE_BEFORE_COMMIT_RECONCILED\n";

    $c=run($s,fn($a)=>$a->start($token,'ai',150000,'en'));
    $store->fault='after-delete';
    expectFailure(fn()=>run($s,fn($a)=>$a->reset($token)));
    verify(countRows($db,'owned_sessions')===1&&files($dir)===0,'Deletion outcome mapping not preserved');
    $s=$make();
    verify(run($s,fn($a)=>$a->get($token,'en'))===null,'Confirmed deletion not recovered');
    verify(countRows($db,'owned_sessions')===0&&countRows($db,'configurator_cases')===0,'Deletion left mapping');
    echo "DELETE_AFTER_COMMIT_RECONCILED\n";

    // Real workspace TTL, independent of the simulation clock.
    $c=run($s,fn($a)=>$a->start($token,'development',100000,'en'));
    $now+=3599;
    verify(json_encode(run($s,fn($a)=>$a->get($token,'en')),JSON_THROW_ON_ERROR)===json_encode($c,JSON_THROW_ON_ERROR),'Session expired early');
    $now+=1;
    verify(run($s,fn($a)=>$a->get($token,'en'))===null,'Expired session visible');
    expectProblem(fn()=>run($s,fn($a)=>$a->next($token,$c['caseId'],$c['revision'],101,'cpu-l4','en')),409,'workspace_required');
    expectProblem(fn()=>run($s,fn($a)=>$a->reset($token)),409,'workspace_required');
    $store->fault='before-delete';
    $fresh=run($s,fn($a)=>$a->workspace($token));
    verify($fresh['token']!==$token&&countRows($db,'owned_sessions')===1&&files($dir)===1,'Uncertain cleanup lost ownership or blocked new workspace');
    run($s,fn($a)=>$a->workspace($fresh['token']));
    verify(countRows($db,'owned_sessions')===0&&countRows($db,'configurator_cases')===0&&files($dir)===0,'Expired case not cleaned');
    verify(countRows($db,'visitors')===1,'Expired visitor not cleaned');
    echo "REAL_TTL_AND_CLEANUP_PASS\n";

    // Active missing state is an explicit recovery failure, never an automatic restart.
    $c=run($s,fn($a)=>$a->start($fresh['token'],'development',100000,'en'));
    $internal=$db->query('SELECT engine_id FROM owned_sessions')->fetchColumn();
    $store->delete((string)$internal);
    expectProblem(fn()=>run($s,fn($a)=>$a->get($fresh['token'],'en')),503,'case_reconciliation_required');
    verify(countRows($db,'owned_sessions')===1,'Lost active state mapping discarded');
    $fresh=run($s,fn($a)=>$a->reset($fresh['token']));
    verify(countRows($db,'owned_sessions')===0,'Explicit reset failed to clear missing state');
    echo "MISSING_ACTIVE_STATE_FAILS_CLOSED_PASS\n";
    $c=run($s,fn($a)=>$a->start($fresh['token'],'development',100000,'en'));
    $changed=$dir.'/catalog-changed.json';
    $data=json_decode(file_get_contents($fixture),true,512,JSON_THROW_ON_ERROR);
    $data['components']['cpu'][0]['price_minor']++;
    file_put_contents($changed,json_encode($data,JSON_THROW_ON_ERROR));
    $different=new CaseService($dir,$graph,$changed,$store,$clock);
    expectProblem(fn()=>run($different,fn($a)=>$a->get($fresh['token'],'en')),503,'case_reconciliation_required');
    verify(countRows($db,'owned_sessions')===1,'Definition drift discarded ownership');
    run($s,fn($a)=>$a->reset($fresh['token']));
    echo "CONFIGURATOR_DEFINITION_PIN_PASS\n";
    echo "CONFIGURATOR_CASE_SERVICE_PASS\n";
}finally{
    unset($db,$s);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($dir);
}
