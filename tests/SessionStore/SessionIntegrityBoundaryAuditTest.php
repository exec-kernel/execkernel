<?php
declare(strict_types=1);

use ExecKernel\Domain\Security\CredentialNotFoundException;
use ExecKernel\Domain\Session\{Context,ContextValidationPolicy,History,SessionState,NullSessionIntegrity,SessionLockInterface};
use ExecKernel\Exception\{SessionIntegrityException,SessionPersistenceConflictException};
use ExecKernel\Infrastructure\Security\{HmacSessionIntegrity,EnvCredentialProvider,InMemoryCredentialProvider};
use ExecKernel\SessionStore\{HmacSessionIntegritySigner,SignedSessionStore,SessionStoreInterface,SessionSignatureStoreInterface,SessionPersistenceResult,LockingSessionStore};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionIntegrityBoundaryAuditTest extends TestCase
{
    private const KEY='synthetic-only-integrity-key';

    private function state(mixed $n=1):SessionState {
        return new SessionState('integrity-audit',0,new Context(['n'=>$n],new ContextValidationPolicy(allowArrays:true)),
            new History([-1],[-2,0]),1,2,2,'1.0.0','2.0.0',flowId:0);
    }

    public static function signers():iterable {
        yield 'infrastructure'=>[HmacSessionIntegrity::class];
        yield 'store'=>[HmacSessionIntegritySigner::class];
    }

    #[DataProvider('signers')]
    public function testSignaturesPreserveStrictTypesAndOrder(string $class):void {
        $signer=new $class(self::KEY);
        foreach([[1,1.0],['1',1],[true,1],[['a'=>1,'b'=>2],['b'=>2,'a'=>1]],[[1,2],[2,1]]] as [$a,$b]) {
            $sig=$signer->sign($this->state($a));
            self::assertTrue($signer->verify($this->state($a),$sig));
            self::assertFalse($signer->verify($this->state($b),$sig));
        }
        self::assertSame((new HmacSessionIntegrity(self::KEY))->sign($this->state(1.0)),
            (new HmacSessionIntegritySigner(self::KEY))->sign($this->state(1.0)));
    }

    #[DataProvider('signers')]
    public function testEmptyKeyRejected(string $class):void {
        $this->expectException(InvalidArgumentException::class);
        new $class('');
    }

    #[DataProvider('signers')]
    public function testLegacyDigestAndOtherKeyDoNotVerify(string $class):void {
        $s=$this->state();
        $normalize=function(mixed $v)use(&$normalize):mixed {
            if(!is_array($v))return $v;
            $v=array_map($normalize,$v);
            if(!array_is_list($v))ksort($v);
            return $v;
        };
        $old=hash_hmac('sha256',json_encode($normalize($s->toArray()),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),self::KEY);
        $signer=new $class(self::KEY);
        self::assertFalse($signer->verify($s,$old));
        self::assertFalse((new $class('synthetic-rotated-key'))->verify($s,$signer->sign($s)));
    }

    public function testConflictingSignatureAliasesRejectRatherThanSelectOne():void {
        $s=$this->state();$signer=new HmacSessionIntegritySigner(self::KEY);
        $sig=$signer->sign($s);
        $p=$s->toArray();
        $p['integrity']=$sig;$p['signature']='different';
        try{SessionState::fromArray($p,integrity:$signer);self::fail('Alias conflict accepted');}
        catch(SessionIntegrityException $e){self::assertSame('EK-SEC-SES-001',$e->ekCode);}
        unset($p['signature']);$p['integrity']='different';
        try{SessionState::fromArray($p,integrity:$signer,signature:$sig);self::fail('Explicit signature hid conflict');}
        catch(SessionIntegrityException $e){self::assertSame('EK-SEC-SES-001',$e->ekCode);}
        $p['integrity']=$p['signature']=$sig;
        self::assertSame($s->toArray(),SessionState::fromArray($p,integrity:$signer,signature:$sig)->toArray());
    }

    public function testBoundSignaturesCannotBeMovedBetweenSessionsOrUsedAsExportSignature():void {
        $inner=new IntegrityAuditStateStore();
        $sigs=new IntegrityAuditSignatureStore();
        $signer=new HmacSessionIntegritySigner(self::KEY);
        $signed=new SignedSessionStore($inner,$sigs,$signer);
        $s=$this->state(1.0);
        self::assertTrue($signed->save('a',$s)->persisted);
        self::assertTrue($signed->save('b',$s)->persisted);
        self::assertNotSame($sigs->data['a'],$sigs->data['b']);
        self::assertFalse($signer->verify($s,$sigs->data['a']));
        self::assertSame($s->toArray(),$signed->load('b')->toArray());
        $sigs->data['b']=$sigs->data['a'];
        $this->expectException(SessionIntegrityException::class);
        $signed->load('b');
    }

    public function testSignedStoreRejectsNoopIntegrity():void {
        $this->expectException(InvalidArgumentException::class);
        new SignedSessionStore(new IntegrityAuditStateStore(),new IntegrityAuditSignatureStore(),new NullSessionIntegrity());
    }

    public function testUnconfirmedOrMismatchedStateDoesNotReplaceSignature():void {
        $inner=new IntegrityAuditStateStore();
        $sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $old=$this->state(1);$signed->save('a',$old);
        $signature=$sigs->data['a'];
        $inner->mode='stateless';
        self::assertFalse($signed->save('a',$this->state(2))->persisted);
        self::assertSame($signature,$sigs->data['a']);
        self::assertSame(1,$sigs->writes);
        self::assertSame($old->toArray(),$signed->load('a')->toArray());
        $inner->mode='mismatch';
        try{$signed->save('a',$this->state(3));self::fail('Wrong state acknowledged');}
        catch(SessionIntegrityException $e){self::assertSame('EK-SEC-SES-001',$e->ekCode);}
        self::assertSame(1,$sigs->writes);
        self::assertSame($signature,$sigs->data['a']);
    }

    public function testSignatureFailureAfterStateWriteCannotAcknowledgeOrEraseEvidence():void {
        $inner=new IntegrityAuditStateStore();
        $sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $signed->save('a',$this->state(1));
        $old=$sigs->data['a'];$sigs->failWrite=true;
        try{$signed->save('a',$this->state(2));self::fail('Incomplete pair acknowledged');}
        catch(SessionIntegrityException $e){
            self::assertSame('signature_persist_failed',$e->context['reason']);
            self::assertTrue($e->context['state_write_confirmed']);
        }
        self::assertSame(2,$inner->data['a']->context->get('n'));
        self::assertSame($old,$sigs->data['a']);
        self::assertSame(2,$inner->writes);
        self::assertSame(2,$sigs->writes);
        $this->expectException(SessionIntegrityException::class);
        $signed->load('a');
    }

    public function testSignatureReadbackMismatchIsNotConfirmation():void {
        $inner=new IntegrityAuditStateStore();$sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $sigs->dropWrite=true;
        try{$signed->save('a',$this->state());self::fail('Lost signature accepted');}
        catch(SessionIntegrityException $e){
            self::assertSame('signature_persist_failed',$e->context['reason']);
            self::assertTrue($e->context['state_write_confirmed']);
        }
        self::assertSame(1,$inner->writes);
        self::assertArrayNotHasKey('a',$sigs->data);
    }

    public function testDeleteCleanupFailureDoesNotPretendStateWasRolledBack():void {
        $inner=new IntegrityAuditStateStore();$sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $signed->save('a',$this->state());
        $sigs->failDelete=true;
        try{$signed->delete('a');self::fail('Incomplete cleanup acknowledged');}
        catch(SessionIntegrityException $e){
            self::assertSame('signature_delete_failed',$e->context['reason']);
            self::assertTrue($e->context['state_delete_confirmed']);
        }
        self::assertNull($signed->load('a'));
        self::assertArrayHasKey('a',$sigs->data);
        self::assertSame(1,$inner->deletes);
    }

    public function testOuterConditionalLockGuardsSignedPairAndStaleCandidate():void {
        $inner=new IntegrityAuditStateStore();$sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $lock=new IntegrityAuditLock();
        $store=new LockingSessionStore($signed,$lock);
        $first=$store->createIfAbsent('a',$this->state(1));
        $next=$store->saveWithExpectedHash('a',$this->state(1.0),$first->stateHash);
        self::assertTrue($next->persisted);
        try{$store->saveWithExpectedHash('a',$this->state(2),$first->stateHash);self::fail('Stale CAS accepted');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertSame(1.0,$store->load('a')->context->get('n'));
        self::assertSame(2,$sigs->writes);
        self::assertSame(2,$inner->writes);
        self::assertFalse($lock->held);
    }

    public function testInnerConditionalLockIsNotAdvertisedAsSignedPairCas():void {
        $this->expectException(InvalidArgumentException::class);
        new SignedSessionStore(new LockingSessionStore(new IntegrityAuditStateStore(),new IntegrityAuditLock()),
            new IntegrityAuditSignatureStore(),new HmacSessionIntegritySigner(self::KEY));
    }

    public function testMemoryCredentialsAreDetachedAndMissingDiagnosticsDoNotExposeName():void {
        $value='synthetic-secret-value';
        $provider=new InMemoryCredentialProvider(['fixture'=>&$value,'empty'=>'','zero'=>'0']);
        $value='changed';
        self::assertSame('synthetic-secret-value',$provider->get('fixture'));
        self::assertSame('0',$provider->get('zero'));
        foreach(['empty','synthetic-secret-name',''] as $name) {
            try{$provider->get($name);self::fail('Unavailable credential accepted');}
            catch(CredentialNotFoundException $e){
                self::assertStringNotContainsString('synthetic-secret',$e->getMessage());
            }
        }
    }

    public function testInvalidCredentialValueRejectedAtConfiguration():void {
        $this->expectException(InvalidArgumentException::class);
        new InMemoryCredentialProvider(['fixture'=>true]);
    }

    public function testEnvironmentProviderObservesRotationWithoutCaching():void {
        $key='EXECKERNEL_EX11_SYNTHETIC_FIXTURE_A782';
        $provider=new EnvCredentialProvider();
        try {
            putenv($key.'=0');self::assertSame('0',$provider->get($key));
            putenv($key.'=synthetic-rotated');self::assertSame('synthetic-rotated',$provider->get($key));
            putenv($key.'=');
            try{$provider->get($key);self::fail('Empty env credential accepted');}
            catch(CredentialNotFoundException $e){self::assertStringNotContainsString($key,$e->getMessage());}
            putenv($key);
            try{$provider->get($key);self::fail('Missing env credential accepted');}
            catch(CredentialNotFoundException $e){self::assertStringNotContainsString($key,$e->getMessage());}
        } finally {putenv($key);}
    }

    public function testCredentialAndSigningKeyObjectsDoNotExposeSecretsThroughDebugOrSerialization():void {
        foreach([new InMemoryCredentialProvider(['fixture'=>self::KEY]),new HmacSessionIntegrity(self::KEY),new HmacSessionIntegritySigner(self::KEY)] as $object) {
            ob_start();var_dump($object);$dump=ob_get_clean();
            self::assertStringNotContainsString(self::KEY,$dump);
            try{serialize($object);self::fail('Secret-bearing object serializable');}
            catch(LogicException $e){self::assertStringNotContainsString(self::KEY,$e->getMessage());}
        }
    }

    public function testBothEntrypointsAgreeOnSessionBoundSealAndKeepDomainsSeparate():void {
        $s=$this->state(['first'=>1.0,'second'=>1]);
        $a=new HmacSessionIntegritySigner(self::KEY);
        $b=new HmacSessionIntegrity(self::KEY);
        $bound=$a->signForSession('a',$s);
        self::assertSame($bound,$b->signForSession('a',$s));
        self::assertTrue($b->verifyForSession('a',$s,$bound));
        self::assertFalse($b->verifyForSession('b',$s,$bound));
        self::assertFalse($a->verify($s,$bound));
        self::assertFalse($a->verifyForSession('a',$s,$a->sign($s)));
        self::assertFalse($a->verifyForSession('a',$this->state(['second'=>1,'first'=>1.0]),$bound));
    }

    public function testIntegrityErrorCannotBecomeStatelessFallback():void {
        $inner=new IntegrityAuditStateStore();$sigs=new IntegrityAuditSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner(self::KEY));
        $store=new \ExecKernel\SessionStore\TimeoutAwareSessionStore(
            new LockingSessionStore($signed,new IntegrityAuditLock()),
            new \ExecKernel\Domain\Engine\NullStopwatch(),statelessOnFailure:true,
        );
        $old=$store->createIfAbsent('a',$this->state(1));
        $sigs->failWrite=true;
        try{$store->saveWithExpectedHash('a',$this->state(1.0),$old->stateHash);self::fail('Integrity failure bypassed');}
        catch(SessionIntegrityException $e){
            self::assertSame('signature_persist_failed',$e->context['reason']);
            self::assertTrue($e->context['state_write_confirmed']);
        }
        self::assertSame(1.0,$inner->data['a']->context->get('n'));
        self::assertSame(2,$inner->writes);
        $this->expectException(SessionIntegrityException::class);
        $store->load('a');
    }

    public function testFailedSignatureGenerationPrecedesStateWrite():void {
        $inner=new IntegrityAuditStateStore();$sigs=new IntegrityAuditSignatureStore();
        $broken=new class implements \ExecKernel\Domain\Session\SessionBoundIntegrityInterface {
            public function sign(SessionState $s):string{return '';}
            public function verify(SessionState $s,string $signature):bool{return false;}
            public function signForSession(string $id,SessionState $s):string{throw new RuntimeException('synthetic-secret');}
            public function verifyForSession(string $id,SessionState $s,string $signature):bool{return false;}
        };
        $store=new SignedSessionStore($inner,$sigs,$broken);
        try{$store->save('a',$this->state());self::fail('Invalid signer allowed write');}
        catch(SessionIntegrityException $e){
            self::assertSame('signature_generation_failed',$e->context['reason']);
            self::assertStringNotContainsString('synthetic-secret',$e->getMessage());
        }
        self::assertSame(0,$inner->writes);self::assertSame(0,$sigs->writes);
    }

}

final class IntegrityAuditStateStore implements SessionStoreInterface {
    public array $data=[];
    public string $mode='normal';
    public int $writes=0;public int $deletes=0;
    public function save(string $id,SessionState $s):SessionPersistenceResult {
        ++$this->writes;
        if($this->mode==='stateless')return SessionPersistenceResult::stateless($s);
        if($this->mode==='mismatch')return SessionPersistenceResult::persisted($this->data[$id]);
        $this->data[$id]=$s;return SessionPersistenceResult::persisted($s);
    }
    public function load(string $id):?SessionState{return $this->data[$id]??null;}
    public function delete(string $id):void{++$this->deletes;unset($this->data[$id]);}
}
final class IntegrityAuditSignatureStore implements SessionSignatureStoreInterface {
    public array $data=[];
    public int $writes=0;public bool $failWrite=false;public bool $dropWrite=false;public bool $failDelete=false;
    public function saveSignature(string $id,string $sig):void {
        ++$this->writes;if($this->failWrite)throw new RuntimeException('synthetic-secret-error');
        if(!$this->dropWrite)$this->data[$id]=$sig;
    }
    public function loadSignature(string $id):?string{return $this->data[$id]??null;}
    public function deleteSignature(string $id):void {
        if($this->failDelete)throw new RuntimeException('synthetic-secret-error');
        unset($this->data[$id]);
    }
}
final class IntegrityAuditLock implements SessionLockInterface {
    public bool $held=false;
    public function acquire(string $id):bool{if($this->held)return false;return $this->held=true;}
    public function release(string $id):void{$this->held=false;}
}
