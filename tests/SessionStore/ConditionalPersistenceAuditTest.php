<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{FixedTimeProvider,NullStopwatch};
use ExecKernel\Domain\Engine\Rules\ContextValueRule;
use ExecKernel\Domain\Session\{Context,ContextValidationPolicy,History,SessionState,SessionLockInterface,StateVersioningInterface,NullSessionLock};
use ExecKernel\Exception\{DependencyFailureException,SessionLockNotAcquiredException,SessionPersistenceConflictException,SerializationException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\SessionStore\{HashStateVersioning,LockingSessionStore,SessionStoreInterface,SessionPersistenceResult,TimeoutAwareSessionStore};
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Application\Api\Middleware\{ExecKernelHttpMiddleware,HttpRequest};
use PHPUnit\Framework\TestCase;

final class ConditionalPersistenceAuditTest extends TestCase
{
    private function state(mixed $value=1,int $node=-7):SessionState {
        return new SessionState('cas-audit',$node,new Context(['n'=>$value],new ContextValidationPolicy(allowArrays:true)),
            new History([],[$node]),1700000000,1700000000,1700000000,flowId:0);
    }
    public function testHashDistinguishesAllDecisionRelevantTypesAndArrayOrder():void {
        $hash=new HashStateVersioning(new ConditionalAuditStore());
        $a=['a'=>1,'b'=>2];$b=['b'=>2,'a'=>1];
        self::assertTrue(ContextValueRule::matches('==',true,$a,$a));
        self::assertFalse(ContextValueRule::matches('==',true,$a,$b));
        $states=array_map(fn($v)=>$this->state($v),[1,1.0,'1',true,$a,$b,[1,2],[2,1]]);
        $tokens=array_map(fn($s)=>$hash->hash($s),$states);
        self::assertCount(count($tokens),array_unique($tokens));
        self::assertSame($tokens[1],$hash->hash($this->state(1.0)));
        self::assertNotSame($tokens[0],(new HashStateVersioning(new ConditionalAuditStore(),'salt'))->hash($states[0]));
    }
    public function testStaleTypedSnapshotCannotOverwriteLatestState():void {
        $inner=new ConditionalAuditStore($this->state(1.0));
        $lock=new ConditionalAuditLock();$hash=new HashStateVersioning($inner);
        $store=new LockingSessionStore($inner,$lock,$hash);
        $stale=$hash->hash($this->state(1));
        try{$store->saveWithExpectedHash('s',$this->state(2),$stale);self::fail('Stale state accepted');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertSame(0,$inner->writes);self::assertSame(1.0,$inner->state->context->get('n'));
        self::assertSame(1,$lock->releases);
    }
    public function testReleaseFailurePreservesConfirmedWriteAndFencesSession():void {
        $inner=new ConditionalAuditStore($this->state());
        $lock=new ConditionalAuditLock();$lock->releaseFails=true;
        $logger=new ConditionalAuditLogger();
        $store=new LockingSessionStore($inner,$lock,logger:$logger);
        $saved=$store->save('s',$this->state(2));
        self::assertTrue($saved->persisted);self::assertSame(2,$inner->state->context->get('n'));
        self::assertContains('lock_release_unconfirmed',$saved->warnings);
        self::assertTrue($store->hasUncertainRelease('s'));self::assertCount(1,$logger->records);
        $lock->releaseFails=false;
        try{$store->save('s',$this->state(3));self::fail('Unresolved lock reused');}
        catch(SessionLockNotAcquiredException $e){self::assertSame('EK-LOCK-001',$e->ekCode);}
        self::assertSame(1,$inner->writes);
    }
    public function testReleaseFailureCannotReplacePrimaryErrorOrConfirmedDelete():void {
        $inner=new ConditionalAuditStore($this->state());
        $lock=new ConditionalAuditLock();$lock->releaseFails=true;
        $logger=new ConditionalAuditLogger();$logger->fails=true;
        $store=new LockingSessionStore($inner,$lock,logger:$logger);
        $primary=new SessionPersistenceConflictException('s');
        $inner->error=$primary;
        try{$store->save('s',$this->state(2));self::fail('Expected primary error');}
        catch(\Throwable $e){self::assertSame($primary,$e);}
        self::assertTrue($store->hasUncertainRelease('s'));self::assertSame(1,$lock->releases);
        $inner->error=null;$other=new LockingSessionStore($inner,new ConditionalAuditLock(releaseFails:true),logger:$logger);
        $other->delete('s');
        self::assertNull($inner->state);self::assertSame(1,$inner->deletes);self::assertTrue($other->hasUncertainRelease('s'));
    }
    public function testAcquireFailureIsTypedAndNeverReleasesOrWrites():void {
        $inner=new ConditionalAuditStore($this->state());$lock=new ConditionalAuditLock();$lock->acquireFails=true;
        $store=new LockingSessionStore($inner,$lock);
        try{$store->save('s',$this->state(2));self::fail('Acquisition failure accepted');}
        catch(SessionLockNotAcquiredException $e){self::assertSame('EK-LOCK-001',$e->ekCode);}
        self::assertSame(0,$inner->writes);self::assertSame(0,$lock->releases);
    }
    public function testKnownNoopLockCannotClaimConditionalWrite():void {
        $inner=new ConditionalAuditStore($this->state());
        $store=new LockingSessionStore($inner,new NullSessionLock());
        self::assertFalse($store->supportsConditionalWrites());
        try{$store->saveWithExpectedHash('s',$this->state(2),(new HashStateVersioning($inner))->hash($this->state()));self::fail('Noop lock accepted CAS');}
        catch(SessionLockNotAcquiredException $e){self::assertSame('EK-LOCK-001',$e->ekCode);}
        self::assertSame(0,$inner->writes);
        self::assertTrue($store->save('s',$this->state(3))->persisted);
    }
    public function testHashFailureAfterAcknowledgementCannotMaskResult():void {
        $inner=new ConditionalAuditStore($this->state());
        $broken=new class implements StateVersioningInterface {
            public function assertVersion(string $id,SessionState $s,?string $expectedHash=null):void{}
            public function hash(SessionState $state):?string{throw new RuntimeException('hash failure');}
        };
        $store=new TimeoutAwareSessionStore($inner,new NullStopwatch(),$broken);
        $result=$store->save('s',$this->state(2));
        self::assertTrue($result->persisted);self::assertNull($result->stateHash);
        self::assertContains('state_hash_unavailable',$result->warnings);
        self::assertSame(1,$inner->writes);self::assertSame(2,$inner->state->context->get('n'));
    }
    public function testConditionalCreateAndTimeoutComposition():void {
        $inner=new ConditionalAuditStore();$lock=new ConditionalAuditLock();
        $store=new TimeoutAwareSessionStore(new LockingSessionStore($inner,$lock),new NullStopwatch(),statelessOnFailure:true);
        self::assertTrue($store->supportsConditionalWrites());
        $initial=$store->createIfAbsent('s',$this->state());
        self::assertTrue($initial->persisted);self::assertSame($store->getStateHash($this->state()),$initial->stateHash);
        try{$store->createIfAbsent('s',$this->state(2));self::fail('Existing session overwritten');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        $next=$store->saveWithExpectedHash('s',$this->state(2),$initial->stateHash);
        self::assertTrue($next->persisted);self::assertSame($store->getStateHash($this->state(2)),$next->stateHash);
        try{$store->saveWithExpectedHash('s',$this->state(3),$initial->stateHash);self::fail('CAS conflict became fallback');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertSame(2,$inner->writes);self::assertSame(2,$inner->state->context->get('n'));
    }
    public function testConditionalStoreUsesActualInnerStateEvenWithMismatchedVersionSource():void {
        $inner=new ConditionalAuditStore($this->state(2));$other=new ConditionalAuditStore($this->state(1));
        $version=new HashStateVersioning($other);
        $store=new LockingSessionStore($inner,new ConditionalAuditLock(),$version);
        try{$store->saveWithExpectedHash('s',$this->state(3),$version->hash($this->state(1)));self::fail('Compared wrong store');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertSame(0,$inner->writes);
    }
    private function graph():ArrayGraphLoader {
        return new ArrayGraphLoader(['graph_code'=>'cas-audit','root_node_id'=>-7,'default_lang'=>'es',
            'nodes'=>[['id'=>-7],['id'=>0,'is_terminal'=>true]],'edges'=>[['id'=>0,'from'=>-7,'to'=>0]]]);
    }
    private function engine():\ExecKernel\Domain\Engine\ExecKernel {
        return (new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
    }
    public function testLocalAdapterRejectsInterleavedCommitAndDoesNotPublish():void {
        $inner=new ConditionalAuditStore($this->state(1));$lock=new ConditionalAuditLock();
        $store=new TimeoutAwareSessionStore(new LockingSessionStore($inner,$lock),new NullStopwatch());
        $engine=$this->engine();$seen=0;
        $engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $adapter=new ExecKernelLocalAdapter($engine,$this->graph(),$store);
        $lock->beforeAcquire=fn()=> $inner->state=$this->state(1.0);
        try{$adapter->next(['session_id'=>'s'],0);self::fail('Interleaved write accepted');}
        catch(\ExecKernel\Exceptions\ExecKernelException $e){self::assertSame('EK-STATE-007',$e->code());}
        self::assertSame(0,$seen);self::assertSame(0,$inner->writes);self::assertSame(1.0,$inner->state->context->get('n'));
    }
    public function testBundledMiddlewareUsesCasAndCreationPrecondition():void {
        $inner=new ConditionalAuditStore($this->state(1));$lock=new ConditionalAuditLock();
        $store=new LockingSessionStore($inner,$lock);
        $engine=$this->engine();$seen=0;$engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $middleware=new ExecKernelHttpMiddleware($engine,$this->graph(),$store);
        $lock->beforeAcquire=fn()=> $inner->state=$this->state(1.0);
        $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/next',['session_id'=>'s','edge_id'=>0]));
        self::assertSame(409,$r->getStatus());self::assertSame('EK-STATE-007',$r->getBody()['error']['ek_code']);
        self::assertSame(0,$seen);self::assertSame(0,$inner->writes);
        $inner->state=null;$lock->beforeAcquire=fn()=> $inner->state=$this->state(7);
        $r=$middleware->handle(new HttpRequest('POST','/execkernel/session/start',['flow'=>'cas-audit','session_id'=>'s']));
        self::assertSame(409,$r->getStatus());self::assertSame('EK-STATE-007',$r->getBody()['error']['ek_code']);
        self::assertSame(7,$inner->state->context->get('n'));self::assertSame(0,$inner->writes);
    }

    public function testDeletedSnapshotCannotResurrectSession():void {
        $inner=new ConditionalAuditStore($this->state());
        $store=new LockingSessionStore($inner,new ConditionalAuditLock());
        $token=$store->getStateHash($inner->state);
        $store->delete('s');
        try{$store->saveWithExpectedHash('s',$this->state(2),$token);self::fail('Deleted state resurrected');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertNull($store->load('s'));self::assertSame(0,$inner->writes);
    }

    public function testHashProviderFailurePrecedesGuardedWrite():void {
        $inner=new ConditionalAuditStore($this->state());
        $lock=new ConditionalAuditLock();
        $broken=new class implements StateVersioningInterface {
            public function assertVersion(string $id,SessionState $s,?string $expectedHash=null):void{}
            public function hash(SessionState $state):?string{
                return $state->context->get('n')===1?'current':null;
            }
        };
        $store=new LockingSessionStore($inner,$lock,$broken);
        try{$store->saveWithExpectedHash('s',$this->state(2),'current');self::fail('Unversioned candidate committed');}
        catch(SerializationException $e){self::assertSame('EK-SYS-003',$e->ekCode);}
        self::assertSame(0,$inner->writes);self::assertSame(1,$lock->releases);
        self::assertSame(1,$inner->state->context->get('n'));
    }

    public function testConfirmedCleanupWarningSurvivesTimeoutWrapperAndEventPublication():void {
        $inner=new ConditionalAuditStore($this->state());
        $lock=new ConditionalAuditLock(releaseFails:true);
        $locked=new LockingSessionStore($inner,$lock);
        $store=new TimeoutAwareSessionStore($locked,new NullStopwatch());
        $engine=$this->engine();$seen=0;
        $engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $adapter=new ExecKernelLocalAdapter($engine,$this->graph(),$store);
        $r=$adapter->next(['session_id'=>'s'],0);
        self::assertSame(0,$r['current_node']??$r['node_id']??$r['state']['current_node']??null);
        self::assertSame(1,$seen);self::assertSame(1,$inner->writes);
        self::assertSame(0,$inner->state->currentNodeId);self::assertTrue($locked->hasUncertainRelease('s'));
        self::assertSame(0,$store->load('s')->currentNodeId);
    }

    public function testConditionalTimeoutCannotSilentlyDowngradeToUnconditional():void {
        $inner=new ConditionalAuditStore($this->state());
        $store=new TimeoutAwareSessionStore($inner,new NullStopwatch(),statelessOnFailure:true);
        self::assertFalse($store->supportsConditionalWrites());
        foreach([fn()=> $store->saveWithExpectedHash('s',$this->state(2),'expected'),
            fn()=> $store->createIfAbsent('s',$this->state(2))] as $op) {
            try{$op();self::fail('Unsupported conditional write accepted');}
            catch(SessionLockNotAcquiredException $e){self::assertSame('EK-LOCK-001',$e->ekCode);}
        }
        self::assertSame(0,$inner->writes);
    }

    public function testCompositeControllerCannotOverwriteConcurrentCreation():void {
        $inner=new ConditionalAuditStore();$lock=new ConditionalAuditLock();
        $store=new LockingSessionStore($inner,$lock);
        $engine=$this->engine();$seen=0;
        $engine->on('runtime.session_started',static function()use(&$seen){++$seen;});
        $engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $controller=new \ExecKernel\Application\Api\Controllers\ExecKernelController($engine,dirname(__DIR__,2),$store);
        $lock->beforeAcquire=fn()=> $inner->state=$this->state(9);
        $r=$controller->handleNext(['scenario'=>'S1','session'=>'s','edge'=>1,'lang'=>'es','timestamp'=>1700000000,'persist'=>true]);
        self::assertSame(409,$r['status']);
        self::assertSame('EK-STATE-007',$r['body']['error']['ek_code']);
        self::assertSame(0,$seen);self::assertSame(0,$inner->writes);
        self::assertSame(9,$inner->state->context->get('n'));
    }

}
final class ConditionalAuditStore implements SessionStoreInterface {
    public int $writes=0;public int $deletes=0;public ?Throwable $error=null;
    public function __construct(public ?SessionState $state=null){}
    public function save(string $id,SessionState $state):SessionPersistenceResult {
        ++$this->writes;if($this->error)throw $this->error;
        $this->state=$state;return SessionPersistenceResult::persisted($state);
    }
    public function load(string $id):?SessionState{return $this->state;}
    public function delete(string $id):void{++$this->deletes;$this->state=null;}
}
final class ConditionalAuditLock implements SessionLockInterface {
    public bool $acquireFails=false;public int $releases=0;public $beforeAcquire=null;
    public function __construct(public bool $releaseFails=false){}
    public function acquire(string $id):bool{
        if($this->acquireFails)throw new RuntimeException('acquire failed');
        if($this->beforeAcquire)($this->beforeAcquire)();
        return true;
    }
    public function release(string $id):void{++$this->releases;if($this->releaseFails)throw new RuntimeException('release failed');}
}
final class ConditionalAuditLogger implements LoggerAdapterInterface {
    public array $records=[];public bool $fails=false;
    public function log(string $level,string $message,array $context=[]):void{
        $this->records[]=[$level,$message,$context];if($this->fails)throw new RuntimeException('observer failed');
    }
}
