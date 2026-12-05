<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\{Context,ContextValidationPolicy,History,SessionState};
use ExecKernel\Exception\{DependencyFailureException,ExecKernelException,InvalidSessionStateException,SerializationException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\{FilesystemSessionStore,SessionStatePersistenceSerializer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersistenceRecoveryAuditTest extends TestCase
{
    private string $dir;
    protected function setUp():void {
        $this->dir=sys_get_temp_dir().'/ek-persistence-audit-'.bin2hex(random_bytes(8));
        mkdir($this->dir,0700);
    }
    protected function tearDown():void {
        foreach(glob($this->dir.'/*')?:[] as $path) {
            if(is_dir($path)&&!is_link($path))rmdir($path);else unlink($path);
        }
        rmdir($this->dir);
    }
    private function path(string $id='s'):string {
        return $this->dir.'/'.hash('sha256',$id).'.json';
    }
    private static function state(array $context=['n'=>1.0,'i'=>1,'text'=>'01','b'=>false],?ContextValidationPolicy $policy=null):SessionState {
        return new SessionState('recovery-audit',0,new Context($context,$policy),
            new History(range(1,300),array_merge([-2],range(1,299),[0])),
            -1,5,4,'1.2.0','2.0.0',flowId:0);
    }
    public function testFilesystemRestartPreservesCompleteTypedState():void {
        $s=self::state();
        $store=new FilesystemSessionStore($this->dir);
        self::assertTrue($store->save('s',$s)->persisted);
        $restored=(new FilesystemSessionStore($this->dir))->load('s');
        self::assertSame($s->toArray(),$restored->toArray());
        self::assertSame(1.0,$restored->context->get('n'));
        self::assertCount(300,$restored->history->edges());
        self::assertCount(301,$restored->history->nodes());
        $raw=json_decode(file_get_contents($this->path()),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('s',$raw['session_id']);
        self::assertSame(1.0,$raw['context']['n']);
    }
    public function testRestartPreservesActualDecision():void {
        $graph=(new ArrayGraphLoader(['graph_code'=>'recover-real','root_node_id'=>-7,'default_lang'=>'es',
            'nodes'=>[['id'=>-7],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]]]]))->load('recover-real');
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $before=$engine->start($graph,'es',new Context(['n'=>1.0]));
        self::assertSame('available',$before->payload['edges'][0]['availability']);
        (new FilesystemSessionStore($this->dir))->save('s',$before->state);
        $restored=(new FilesystemSessionStore($this->dir))->load('s');
        $newEngine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $resume=$newEngine->resume($graph,$restored,'es');
        self::assertSame($before->payload,$resume->payload);
        $expected=$engine->choose($graph,$before->state,0,'es');
        $actual=$newEngine->choose($graph,$restored,0,'es');
        self::assertSame($expected->state->toArray(),$actual->state->toArray());
        self::assertSame($expected->payload,$actual->payload);
    }
    public function testLegacyAbsoluteTimestampsUseUtcAndSignedEpoch():void {
        $p=self::state()->toArray();
        $p['created_at']='-1';
        $p['updated_at']='1970-01-01T00:00:05Z';
        $p['last_transition_at']='1970-01-01 00:00:04';
        $old=date_default_timezone_get();
        try {
            foreach(['Pacific/Honolulu','Europe/Madrid'] as $tz) {
                date_default_timezone_set($tz);
                $s=(new SessionStatePersistenceSerializer())->deserialize($p);
                self::assertSame([-1,5,4],[$s->createdAt,$s->updatedAt,$s->lastTransitionAt]);
            }
        } finally {date_default_timezone_set($old);}
    }
    public static function badTimes():iterable {
        foreach(['tomorrow','now','+1 day','2024-02-30T10:00:00Z','2024-01-01T25:00:00Z','9223372036854775808','-9223372036854775809','1e3','1.5',1.5,true,null] as $i=>$v)yield 'timestamp '.$i=>[$v];
    }
    #[DataProvider('badTimes')]
    public function testInvalidTimestampRejected(mixed $value):void {
        $p=self::state()->toArray();
        $p['created_at']=$p['updated_at']=$p['last_transition_at']=$value;
        $this->expectException(InvalidSessionStateException::class);
        (new SessionStatePersistenceSerializer())->deserialize($p);
    }
    public static function corruptFields():iterable {
        yield 'missing context'=>[static function(&$p){unset($p['context']);}];
        yield 'null context'=>[static function(&$p){$p['context']=null;}];
        yield 'missing history'=>[static function(&$p){unset($p['history']);}];
        yield 'null history'=>[static function(&$p){$p['history']=null;}];
        yield 'missing edges'=>[static function(&$p){unset($p['history']['edges']);}];
        yield 'missing nodes'=>[static function(&$p){unset($p['history']['nodes']);}];
    }
    #[DataProvider('corruptFields')]
    public function testIncompletePersistedStateIsNotDefaulted(callable $change):void {
        $p=self::state()->toArray();$change($p);
        $this->expectException(InvalidSessionStateException::class);
        (new SessionStatePersistenceSerializer())->deserialize($p);
    }
    public function testWrongSessionIdentityAndDuplicateJsonRejectedWithoutDeletingEvidence():void {
        $store=new FilesystemSessionStore($this->dir);
        $store->save('s',self::state());
        $p=json_decode(file_get_contents($this->path()),true);
        $p['session_id']='other';
        $raw=json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        foreach([$raw,str_replace('"session_id":"other"','"session_id":"s","session_id":"s"',$raw),
            str_replace('"session_id":"other"','"session_id":"s"',str_replace('"n":1.0','"n":1.0,"n":2.0',$raw))] as $bad) {
            file_put_contents($this->path(),$bad);
            try{$store->load('s');self::fail('Corrupt session accepted');}
            catch(ExecKernelException $e){self::assertContains($e->ekCode,['EK-SESSION-002','EK-SYS-003']);}
            self::assertSame($bad,file_get_contents($this->path()));
        }
    }
    public function testCorruptFileAndWrongFileTypeAreNotMissingSession():void {
        $store=new FilesystemSessionStore($this->dir);
        self::assertNull($store->load('s'));
        file_put_contents($this->path(),'{');
        try{$store->load('s');self::fail('Invalid JSON accepted');}
        catch(SerializationException $e){self::assertSame('EK-SYS-003',$e->ekCode);}
        self::assertSame('{',file_get_contents($this->path()));
        unlink($this->path());mkdir($this->path());
        try{$store->load('s');self::fail('Directory treated as missing');}
        catch(DependencyFailureException $e){self::assertSame('EK-SYS-002',$e->ekCode);}
        try{$store->save('s',self::state());self::fail('Directory overwritten');}
        catch(DependencyFailureException $e){self::assertSame('EK-SYS-002',$e->ekCode);}
        self::assertSame([$this->path()],glob($this->dir.'/*'));
    }
    public function testUnrepresentableStateFailsBeforeReplacingExistingSession():void {
        foreach([new InMemorySessionStore(),new FilesystemSessionStore($this->dir)] as $store) {
            $before=self::state();$store->save('s',$before);
            foreach([INF,NAN,"\xff"] as $value) {
                try{$store->save('s',self::state(['n'=>$value]));self::fail('Invalid JSON value acknowledged');}
                catch(InvalidSessionStateException $e){self::assertSame('EK-SESSION-002',$e->ekCode);}
                $malformed=$before->toArray();$malformed['context']['n']=$value;
                try{(new SessionStatePersistenceSerializer())->deserialize($malformed);self::fail('Invalid persisted JSON value accepted');}
                catch(SerializationException $e){self::assertSame('EK-SYS-003',$e->ekCode);}
                self::assertSame($before->toArray(),$store->load('s')->toArray());
            }
        }
    }
    public function testConfiguredContextPolicyAndSeedIsolation():void {
        $policy=new ContextValidationPolicy(allowArrays:true);
        $serializer=new SessionStatePersistenceSerializer($policy);
        $s=self::state(['nested'=>['n'=>1.0,'l'=>[1,2]]],$policy);
        foreach([new InMemorySessionStore(serializer:$serializer),new FilesystemSessionStore($this->dir,$serializer)] as $store){
            self::assertTrue($store->save('s',$s)->persisted);
            self::assertSame($s->toArray(),$store->load('s')->toArray());
        }
        $default=new InMemorySessionStore();
        try{$default->save('s',$s);self::fail('Incompatible context policy acknowledged');}
        catch(InvalidSessionStateException $e){self::assertSame('EK-SESSION-002',$e->ekCode);}
        self::assertNull($default->load('s'));
        $n=1.0;$p=self::state()->toArray();$p['context']['n']=&$n;
        $seed=new InMemorySessionStore(['s'=>$p]);$n=9.0;
        self::assertSame(1.0,$seed->load('s')->context->get('n'));
    }

    public function testRawJsonRejectsOversizedIntegerAndEscapedDuplicateKey():void {
        $store=new FilesystemSessionStore($this->dir);$store->save('s',self::state());
        $valid=file_get_contents($this->path());
        foreach ([
            str_replace('"n":1.0','"n":9223372036854775808',$valid),
            str_replace('"n":1.0','"n":1.0,"\u006e":2.0',$valid),
        ] as $bad) {
            file_put_contents($this->path(),$bad);
            try{$store->load('s');self::fail('Ambiguous JSON accepted');}
            catch(SerializationException $e){self::assertSame('EK-SYS-003',$e->ekCode);}
            self::assertSame($bad,file_get_contents($this->path()));
        }
        file_put_contents($this->path(),$valid);
        self::assertSame(1.0,$store->load('s')->context->get('n'));
    }

    public function testSeedRejectsIdentityConflictAndObjectWithoutExecutingIt():void {
        $p=self::state()->toArray();$p['session_id']='other';
        try{new InMemorySessionStore(['s'=>$p]);self::fail('Conflicting seed identity');}
        catch(InvalidSessionStateException $e){self::assertSame('EK-SESSION-002',$e->ekCode);}
        $called=false;
        $p=self::state()->toArray();
        $p['extra']=new class($called) implements JsonSerializable{
            public function __construct(private bool &$called){}
            public function jsonSerialize():mixed{$this->called=true;return [];}
        };
        try{new InMemorySessionStore(['s'=>$p]);self::fail('Nondeclarative seed accepted');}
        catch(SerializationException $e){self::assertSame('EK-SYS-003',$e->ekCode);}
        self::assertFalse($called);
    }

    public function testMissingDirectoryAndNonregularEntryAreDependencyFailures():void {
        $sub=$this->dir.'/sub';$store=new FilesystemSessionStore($sub);
        rmdir($sub);
        try{$store->load('s');self::fail('Unavailable directory treated as absent session');}
        catch(DependencyFailureException $e){self::assertSame('EK-SYS-002',$e->ekCode);}
        mkdir($sub);
        $target=$sub.'/target';
        file_put_contents($target,'sentinel');
        $entry=$sub.'/'.hash('sha256','s').'.json';
        symlink($target,$entry);
        try {
            foreach (['load','save','delete'] as $operation) {
                try{
                    $operation==='save'?$store->save('s',self::state()):$store->$operation('s');
                    self::fail('Nonregular entry accepted');
                }catch(DependencyFailureException $e){self::assertSame('EK-SYS-002',$e->ekCode);}
                self::assertSame('sentinel',file_get_contents($target));
                self::assertTrue(is_link($entry));
            }
        } finally {unlink($entry);unlink($target);rmdir($sub);}
    }

}
