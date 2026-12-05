<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Sandbox;

use Closure;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Infrastructure\Loader\GraphJsonRootGuard;

/** Transport to a trusted launcher; the launcher owns OS isolation. */
final class DockerIsolatedDriver implements SandboxDriverInterface
{
    private const STANDARD_ERRORS = [
        'SANDBOX_TIMEOUT','SANDBOX_SECURITY_VIOLATION','SANDBOX_INVALID_RETURN',
        'SANDBOX_RUNTIME_ERROR','SANDBOX_INTERNAL_FAILURE',
    ];
    private readonly ?Closure $executor;

    public function __construct(
        ?callable $executor=null,
        private readonly string|array|null $command=null,
        private readonly int $timeoutMs=200,
        private readonly ?string $workingDirectory=null,
        private readonly array $env=[],
    ) {
        if($timeoutMs<=0)throw new \InvalidArgumentException('Sandbox timeout must be positive.');
        $this->executor=$executor===null?null:Closure::fromCallable($executor);
    }

    public function execute(string $code,array $context):SandboxResult
    {
        try {
            $json=SandboxWire::encode(['code'=>$code,'context'=>$context]);
            if(trim($code)==='')return SandboxWire::failure('SANDBOX_INVALID_RETURN');
            if($this->executor!==null){
                $start=hrtime(true);
                $result=($this->executor)($code,$context);
                if((hrtime(true)-$start)/1e6 >= $this->timeoutMs)return SandboxWire::failure('SANDBOX_TIMEOUT');
                return $this->normalize($result);
            }
            if($this->command===null)return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
            $process=BoundedSandboxProcess::run($this->command,$json,$this->timeoutMs,$this->workingDirectory,$this->env);
            if($process['error']!==null)return SandboxWire::failure($process['error']);
            if($process['exit']!==0||trim($process['stderr'])!=='')return SandboxWire::failure('SANDBOX_RUNTIME_ERROR');
            $raw=trim($process['stdout']);
            if(!str_starts_with($raw,'{'))return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
            $response=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            GraphJsonRootGuard::assertUnique($raw);
            return $this->normalize($response);
        } catch(\Throwable) {
            return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
        }
    }

    private function normalize(mixed $result):SandboxResult
    {
        if($result instanceof SandboxResult){
            $result=['allowed'=>$result->allowed,'errorCode'=>$result->errorCode];
        }
        if(!is_array($result))return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
        if(!isset($result['allowed'])||!is_bool($result['allowed']))return SandboxWire::failure('SANDBOX_INVALID_RETURN');
        $error=$result['errorCode']??null;
        if($error===null)return new SandboxResult($result['allowed'],null);
        if(!is_string($error))return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
        return SandboxWire::failure(in_array($error,self::STANDARD_ERRORS,true)?$error:'SANDBOX_RUNTIME_ERROR');
    }
}
