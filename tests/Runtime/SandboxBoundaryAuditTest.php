<?php
declare(strict_types=1);

use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Infrastructure\Sandbox\{DockerIsolatedDriver,FiberTimeoutDriver,PHPDisabledFunctionsDriver};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Domain\Engine\{FixedTimeProvider,NullStopwatch};
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Exception\ExecKernelException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SandboxBoundaryAuditTest extends TestCase
{
    public static function nonBoolean():iterable {
        foreach(['return 1;','return 0;','return "1";','return "0";','return null;','return [];'] as $code) yield [$code];
    }
    #[DataProvider('nonBoolean')]
    public function testFiberStrictBoolean(string $code):void {
        $r=(new FiberTimeoutDriver())->execute($code,[]);
        self::assertFalse($r->allowed);
        self::assertSame('SANDBOX_INVALID_RETURN',$r->errorCode);
    }

    public function testUnavailablePhpBinaryNeverFallsBackToInProcess():void {
        $r=(new PHPDisabledFunctionsDriver(phpBinary:'/nonexistent/ek-test-php'))->execute('return true;',[]);
        self::assertFalse($r->allowed);
        self::assertNotNull($r->errorCode);
    }

    public function testProcessPreservesFloatAndRejectsUnexpectedOutput():void {
        $d=new PHPDisabledFunctionsDriver(timeoutMs:1000,phpBinary:PHP_BINARY);
        self::assertTrue($d->execute('return $api->context->get("v") === 1.0;',['context'=>['v'=>1.0]])->allowed);
        $r=$d->execute('echo "synthetic-output"; return true;',[]);
        self::assertFalse($r->allowed);
        self::assertNotNull($r->errorCode);
    }

    public function testFiberUnexpectedOutputDoesNotLeakOrAllow():void {
        ob_start();
        try{$r=(new FiberTimeoutDriver())->execute('echo "synthetic-output"; return true;',[]);}
        finally{$output=ob_get_clean();}
        self::assertSame('',$output);
        self::assertFalse($r->allowed);
        self::assertNotNull($r->errorCode);
    }

    public function testDockerExecutorExceptionIsTypedAndDoesNotExposeRawMessage():void {
        $d=new DockerIsolatedDriver(executor:static fn()=>throw new RuntimeException('synthetic-private-marker'));
        $r=$d->execute('return true;',[]);
        self::assertFalse($r->allowed);
        self::assertNotNull($r->errorCode);
        self::assertStringNotContainsString('synthetic-private-marker',json_encode($r,JSON_THROW_ON_ERROR));
    }

    public function testContradictoryExecutorOutcomeCannotAllow():void {
        foreach([['allowed'=>true,'errorCode'=>'SANDBOX_TIMEOUT','debugOutput'=>'synthetic-private-marker'],
                 new SandboxResult(true,'SANDBOX_RUNTIME_ERROR','synthetic-private-marker')] as $value) {
            $r=(new DockerIsolatedDriver(executor:fn()=>$value))->execute('return true;',[]);
            self::assertFalse($r->allowed);
            self::assertNotNull($r->errorCode);
            self::assertStringNotContainsString('synthetic-private-marker',json_encode($r,JSON_THROW_ON_ERROR));
        }
    }

    public function testDockerCommandValidProtocolAndNoInheritedEnvironment():void {
        $name='EK_EX11_SYNTHETIC_PROCESS_MARKER';
        putenv($name.'=synthetic-private-marker');
        try {
            // The trusted worker fixture inspects ONLY the synthetic variable.
            $fixture='echo json_encode(["allowed"=>getenv("EK_EX11_SYNTHETIC_PROCESS_MARKER")===false,"errorCode"=>null]);';
            $d=new DockerIsolatedDriver(command:escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($fixture),timeoutMs:1000);
            $r=$d->execute('return true;',[]);
            self::assertTrue($r->allowed);
            self::assertNull($r->errorCode);
        } finally {putenv($name);}
    }

    public function testDockerRejectsDuplicateJsonKeysAndRawDiagnostics():void {
        $fixture='echo \'{"allowed":false,"allowed":true,"errorCode":null}\';';
        $d=new DockerIsolatedDriver(command:escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($fixture),timeoutMs:1000);
        $r=$d->execute('return true;',[]);
        self::assertFalse($r->allowed);
        self::assertNotNull($r->errorCode);
    }

    public function testFactoryAcceptsRealSandboxInterfaceAndDeniesMalformedResult():void {
        $g=(new ArrayGraphLoader(['graph_code'=>'sandbox-audit','root_node_id'=>1,'default_lang'=>'es',
            'nodes'=>[['id'=>1],['id'=>2,'is_terminal'=>true]],'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'conditions'=>[['edge_id'=>10,'rule'=>'custom_rule','params'=>['handler'=>'check']]]]))->load('sandbox-audit');
        $d=new FiberTimeoutDriver();
        $e=(new ExecKernelFactory())->build(customRules:['check'=>'return 1;'],sandboxDriver:$d,
            timeProvider:FixedTimeProvider::fromTimestamp(1700000000),stopwatch:new NullStopwatch());
        $s=$e->start($g,'es',new Context(['v'=>1]))->state;
        $before=$s->toArray();
        try{$e->choose($g,$s,10,'es');self::fail('Nonboolean result allowed');}
        catch(ExecKernelException $err){self::assertSame('EK-RULE-022',$err->ekCode);}
        self::assertSame($before,$s->toArray());
    }

    public function testRealWorkerProtocolRejectsUnexpectedOutputAndPreservesTypedContext():void {
        $driver=new DockerIsolatedDriver(command:[PHP_BINARY,dirname(__DIR__,2).'/tools/sandbox/docker_worker.php'],timeoutMs:1000);
        $r=$driver->execute('return $api->context->get("v") === 1.0;',['context'=>['v'=>1.0]]);
        self::assertTrue($r->allowed);
        self::assertNull($r->errorCode);
        foreach(['return 1;','echo "synthetic-output"; return true;'] as $code){
            $r=$driver->execute($code,[]);
            self::assertFalse($r->allowed);
            self::assertSame('SANDBOX_INVALID_RETURN',$r->errorCode);
            self::assertStringNotContainsString('synthetic-output',json_encode($r,JSON_THROW_ON_ERROR));
        }
    }

    public function testBoundedTransportHandlesTimeoutAndExcessOutput():void {
        // These are trusted process fixtures, not code supplied to the rule.
        $d=new DockerIsolatedDriver(command:[PHP_BINARY,'-r','usleep(300000); echo "{}";'],timeoutMs:40);
        $r=$d->execute('return true;',[]);
        self::assertFalse($r->allowed);
        self::assertSame('SANDBOX_TIMEOUT',$r->errorCode);
        $d=new DockerIsolatedDriver(command:[PHP_BINARY,'-r','echo str_repeat("x", 70000);'],timeoutMs:1000);
        $r=$d->execute('return true;',[]);
        self::assertFalse($r->allowed);
        self::assertSame('SANDBOX_INVALID_RETURN',$r->errorCode);
    }

    public function testLargeInputCannotBlockBeforeDeadline():void {
        $d=new DockerIsolatedDriver(command:[PHP_BINARY,'-r','usleep(300000);'],timeoutMs:40);
        $r=$d->execute('return true;',['context'=>['fixture'=>str_repeat('x',262144)]]);
        self::assertFalse($r->allowed);
        self::assertSame('SANDBOX_TIMEOUT',$r->errorCode);
    }

    public function testInvalidInputDoesNotInvokeExecutor():void {
        $calls=0;
        $d=new DockerIsolatedDriver(executor:function()use(&$calls){++$calls;return ['allowed'=>true];});
        foreach([['v'=>INF],['v'=>str_repeat('x',1048576)]] as $context){
            $r=$d->execute('return true;',$context);
            self::assertFalse($r->allowed);
            self::assertSame('SANDBOX_INTERNAL_FAILURE',$r->errorCode);
        }
        self::assertSame(0,$calls);
    }

    public function testPhpSubprocessCleanupAfterSuccessAndFailure():void {
        $dir=sys_get_temp_dir().'/ek-sandbox-boundary-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        try {
            $driver=new PHPDisabledFunctionsDriver(timeoutMs:1000,phpBinary:PHP_BINARY,openBasedir:$dir);
            self::assertTrue($driver->execute('return true;',[])->allowed);
            self::assertFalse($driver->execute('return "invalid";',[])->allowed);
            self::assertSame([],glob($dir.'/*'));
        } finally {rmdir($dir);}
    }

    public function testCustomRuleDriverExceptionMapsToEkCode():void {
        $g=(new ArrayGraphLoader(['graph_code'=>'sandbox-error','root_node_id'=>1,'default_lang'=>'es',
            'nodes'=>[['id'=>1],['id'=>2,'is_terminal'=>true]],'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'conditions'=>[['edge_id'=>10,'rule'=>'custom_rule','params'=>['handler'=>'check']]]]))->load('sandbox-error');
        $driver=new class implements \ExecKernel\Domain\Security\SandboxDriverInterface {
            public function execute(string $code,array $context):SandboxResult{
                throw new RuntimeException('synthetic-private-marker');
            }
        };
        $engine=(new ExecKernelFactory())->build(customRules:['check'=>'return true;'],sandboxDriver:$driver,
            timeProvider:FixedTimeProvider::fromTimestamp(1700000000),stopwatch:new NullStopwatch());
        $state=$engine->start($g,'es')->state;
        try{$engine->choose($g,$state,10,'es');self::fail('Driver failure allowed transition');}
        catch(ExecKernelException $e){
            self::assertSame('EK-RULE-021',$e->ekCode);
            self::assertStringNotContainsString('synthetic-private-marker',json_encode($e->context,JSON_THROW_ON_ERROR));
        }
        self::assertSame(1,$state->currentNodeId);
    }

}
