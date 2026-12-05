<?php
declare(strict_types=1);

/* Local multiprocess audit, not a distributed lock implementation. */
require_once __DIR__.'/../../benchmarks/bootstrap.php';

use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernelEvent;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\LockingSessionStore;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

final class AuditFlock implements SessionLockInterface {
    private array $handles = [];
    public function __construct(private readonly string $directory) {}
    public function acquire(string $sessionId): bool {
        if (isset($this->handles[$sessionId])) return false;
        $handle = fopen($this->directory.'/'.hash('sha256',$sessionId).'.lock','c');
        if ($handle === false) throw new RuntimeException('Unable to open audit lock');
        if (!flock($handle, LOCK_EX|LOCK_NB)) { fclose($handle); return false; }
        $this->handles[$sessionId] = $handle;
        return true;
    }
    public function release(string $sessionId): void {
        $handle=$this->handles[$sessionId]??null;
        if ($handle !== null) { unset($this->handles[$sessionId]); flock($handle,LOCK_UN); fclose($handle); }
    }
}
final class AuditBridge implements EventBridgeInterface {
    public int $published=0;
    public function publish(ExecKernelEvent $event): void { ++$this->published; }
}
function check(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function awaitFile(string $path): void {
    $deadline=hrtime(true)+8_000_000_000;
    while (!is_file($path)) {
        if (hrtime(true)>$deadline) throw new RuntimeException('Barrier timeout: '.basename($path));
        clearstatcache(true,$path);
        usleep(1000);
    }
}
function output(array $data): void { echo json_encode($data,JSON_THROW_ON_ERROR).PHP_EOL; }
set_error_handler(static function(int $severity,string $message,string $file,int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message,0,$severity,$file,$line);
});
if (($argv[1]??'')==='worker') {
    [$mode,$directory,$id,$sessionId]=array_slice($argv,2);
    $store=new FilesystemSessionStore($directory.'/states');
    $lock=new AuditFlock($directory);
    $bridge=new AuditBridge();
    $engine=(new ExecKernelFactory())->build(eventBridge:$bridge);
    $graph=GraphFixtures::smallGraph();
    if ($mode==='typed-cas'||$mode==='create-cas') {
        $wrapped=new LockingSessionStore($store,$lock);
        $state=$store->load($sessionId);
        if ($mode==='typed-cas') {
            check($state!==null && $state->context->get('n')===1,'Initial typed snapshot missing');
            $expected=$wrapped->getStateHash($state);
            $candidate=$state->withContext(new Context(['n'=>$id==='t1'?1.0:2]));
        } else {
            check($state===null,'Creation race started with existing session');
            $candidate=$engine->start($graph,'es',new Context(['worker'=>$id]),sessionId:$sessionId,timestamp:1700000000,deferEvents:true)->state;
        }
        touch($directory.'/ready-'.$id);
        awaitFile($directory.'/go-'.$id);
        try {
            $saved=$mode==='typed-cas'
                ?$wrapped->saveWithExpectedHash($sessionId,$candidate,$expected)
                :$wrapped->createIfAbsent($sessionId,$candidate);
            check($saved->persisted && $saved->stateHash===$wrapped->getStateHash($candidate),'Conditional acknowledgement invalid');
            output(['id'=>$id,'pid'=>getmypid(),'code'=>'OK']);
        } catch(ExecKernelException $e) {
            output(['id'=>$id,'pid'=>getmypid(),'code'=>$e->ekCode]);
        }
        exit;
    }
    $state=$store->load($sessionId);
    check($state!==null,'Missing initial state');
    $versioning=new HashStateVersioning($store);
    $expected=$versioning->hash($state);
    $result=$engine->choose($graph,$state,1,'es',sessionId:$sessionId,timestamp:1700000001,deferEvents:true);
    check($result->state->history()->edges()===[1] && $state->history()->edges()===[],'Mutation or incorrect traversal');
    check($bridge->published===0,'Published before save');
    touch($directory.'/ready-'.$id);
    awaitFile($directory.'/go-'.$id);
    if ($mode==='raw') {
        $errors=0;
        $first=null;
        for($i=0;$i<150;++$i) {
            try {
                $candidate=$result->state->withContext(new Context(['worker'=>$id,'iteration'=>$i]));
                $store->save($sessionId,$candidate);
                $read=$store->load($sessionId);
                check($read!==null && $read->history()->edges()===[1],'Invalid read');
                $marker=$read->context->all();
                check(in_array($marker['worker']??null,['h','i','j','k','l','m','n','o'],true)
                    && is_int($marker['iteration']??null) && $marker['iteration']>=0 && $marker['iteration']<150,'Incomplete candidate');
            } catch(Throwable $e) { ++$errors; $first??=$e->getMessage(); }
        }
        output(['id'=>$id,'pid'=>getmypid(),'errors'=>$errors,'first_error'=>$first]);
        exit;
    }
    try {
        $saved=(new LockingSessionStore($store,$lock,$versioning))->saveWithExpectedHash($sessionId,$result->state,$expected);
        check($saved->persisted,'Not confirmed');
        check($result->eventBatch?->publish()===true,'Publication failed');
        check($result->eventBatch?->publish()===false,'Duplicate publication');
        output(['id'=>$id,'pid'=>getmypid(),'code'=>'OK','published'=>$bridge->published]);
    } catch(ExecKernelException $e) {
        $result->eventBatch?->discard();
        output(['id'=>$id,'pid'=>getmypid(),'code'=>$e->ekCode,'published'=>$bridge->published]);
    }
    exit;
}
check(getenv('EXECKERNEL_BENCH_ACK')==='isolated','Explicit isolated audit required');
$dir=sys_get_temp_dir().'/execkernel-concurrency-'.bin2hex(random_bytes(12));
check(mkdir($dir,0700),'Cannot create scratch directory');
$children=[];
function spawn(string $mode,string $dir,string $id,string $sessionId): void {
    global $children;
    $process=proc_open([PHP_BINARY,__FILE__,'worker',$mode,$dir,$id,$sessionId],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    check(is_resource($process),'Unable to spawn worker'); fclose($pipes[0]);
    $children[$id]=[$process,$pipes];
}
function finish(string $id): array {
    global $children;
    [$proc,$pipes]=$children[$id];
    $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]); $code=proc_close($proc);
    unset($children[$id]);
    check($code===0,'Worker '.$id.' failed: '.$err);
    return json_decode($out,true,512,JSON_THROW_ON_ERROR);
}
function clean(string $dir): void {
    foreach(new FilesystemIterator($dir) as $file) {
        if ($file->isDir() && !$file->isLink()) clean($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($dir);
}
try {
    $store=new FilesystemSessionStore($dir.'/states');
    $engine=(new ExecKernelFactory())->build();
    $graph=GraphFixtures::smallGraph();
    $seed=static function(string $id) use($store,$engine,$graph): void {
        $root=$engine->start($graph,'es',new Context(['session'=>$id]),sessionId:$id,timestamp:1700000000);
        $store->save($id,$root->state);
    };
    // Two independent processes take the same snapshot before either writes.
    $seed('shared');
    spawn('cas',$dir,'a','shared');spawn('cas',$dir,'b','shared');
    awaitFile($dir.'/ready-a');awaitFile($dir.'/ready-b');
    touch($dir.'/go-a');$a=finish('a');touch($dir.'/go-b');$b=finish('b');
    check($a['code']==='OK' && $a['published']>0 && $b['code']==='EK-STATE-007' && $b['published']===0,'Stale state was accepted or published');
    check($store->load('shared')?->history()->edges()===[1],'CAS state mismatch');
    output(['case'=>'same_session_stale_cas','workers'=>[$a,$b]]);
    // Both workers observe the same version. The only committed change
    // is the PHP numeric type (1 -> 1.0), with all timestamps unchanged.
    $typed=$engine->start($graph,'es',new Context(['n'=>1]),sessionId:'typed',timestamp:1700000000)->state;
    $store->save('typed',$typed);
    spawn('typed-cas',$dir,'t1','typed');spawn('typed-cas',$dir,'t2','typed');
    awaitFile($dir.'/ready-t1');awaitFile($dir.'/ready-t2');
    touch($dir.'/go-t1');$t1=finish('t1');touch($dir.'/go-t2');$t2=finish('t2');
    check($t1['code']==='OK'&&$t2['code']==='EK-STATE-007','Typed stale snapshot accepted');
    check($store->load('typed')?->context->get('n')===1.0,'Typed committed state overwritten');
    output(['case'=>'typed_snapshot_conflict','workers'=>[$t1,$t2]]);
    // Both creators observed absence before either commit.
    spawn('create-cas',$dir,'c1','create-race');spawn('create-cas',$dir,'c2','create-race');
    awaitFile($dir.'/ready-c1');awaitFile($dir.'/ready-c2');
    touch($dir.'/go-c1');$c1=finish('c1');touch($dir.'/go-c2');$c2=finish('c2');
    check($c1['code']==='OK'&&$c2['code']==='EK-STATE-007','Concurrent create overwrote session');
    check($store->load('create-race')?->context->get('worker')==='c1','Creation winner overwritten');
    output(['case'=>'conditional_creation_race','workers'=>[$c1,$c2]]);
    // A lock held by a different process must prevent any write.
    $seed('locked');$held=new AuditFlock($dir);
    check($held->acquire('locked'),'Unable to acquire parent lock');
    spawn('cas',$dir,'c','locked');awaitFile($dir.'/ready-c');touch($dir.'/go-c');$c=finish('c');
    check($c['code']==='EK-LOCK-001' && $c['published']===0 && $store->load('locked')?->history()->edges()===[],'Contended lock did not protect state');
    $held->release('locked');
    output(['case'=>'held_lock','worker'=>$c]);
    // Distinct sessions overlap and have isolated state and publication.
    $ids=['d','e','f','g'];foreach($ids as $id) { $seed($id);spawn('cas',$dir,$id,$id); }
    foreach($ids as $id) awaitFile($dir.'/ready-'.$id);
    foreach($ids as $id) touch($dir.'/go-'.$id);
    $results=[];foreach($ids as $id) {
        $r=finish($id);check($r['code']==='OK' && $r['published']>0,'Independent session failed');
        check($store->load($id)?->context->all()===['session'=>$id],'Session leakage');
        $results[]=$r;
    }
    output(['case'=>'distinct_sessions','workers'=>$results]);
    // Without a coordinating lock, writes must still be individually atomic;
    // last-writer-wins is not CAS and does not guarantee logical concurrency.
    $seed('raw');$ids=['h','i','j','k','l','m','n','o'];
    foreach($ids as $id) spawn('raw',$dir,$id,'raw');
    foreach($ids as $id) awaitFile($dir.'/ready-'.$id);
    foreach($ids as $id) touch($dir.'/go-'.$id);
    $results=[];foreach($ids as $id) $results[]=finish($id);
    $errors=array_sum(array_column($results,'errors'));
    output(['case'=>'raw_filesystem_competing_writes','attempts'=>1200,'errors'=>$errors,'workers'=>$results]);
    check($errors===0,'Raw concurrent storage produced failures');
} finally {
    foreach($children as [$proc,$pipes]) { proc_terminate($proc); foreach($pipes as $p) if(is_resource($p)) fclose($p);proc_close($proc); }
    clean($dir);
}
