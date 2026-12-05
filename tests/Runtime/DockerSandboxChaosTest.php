<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\Rules\CustomRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SandboxDriverUnavailableException;
use ExecKernel\Exception\SandboxInvalidReturnException;
use ExecKernel\Exception\SandboxRuntimeException;
use ExecKernel\Infrastructure\Sandbox\DockerIsolatedDriver;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class DockerSandboxChaosTest extends TestCase
{
    public function testDockerSandboxRejectsInvalidFormat(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => ['allowed' => 'nope'],
        );

        $result = $driver->execute('return true;', $this->sandboxContext());

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_INVALID_RETURN', $result->errorCode);
    }

    public function testDockerSandboxInvalidFormatMapsToInvalidReturnException(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => ['allowed' => 'nope'],
        );

        $rule = new CustomRule(['chaos' => 'return true;'], $driver);

        $this->expectException(SandboxInvalidReturnException::class);

        $rule->evaluate(['handler' => 'chaos', 'args' => []], $this->edge(), $this->state());
    }

    public function testDockerSandboxNormalizesInvalidErrorCode(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => ['allowed' => false, 'errorCode' => 'SANDBOX_BAD'],
        );

        $result = $driver->execute('return false;', $this->sandboxContext());

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_RUNTIME_ERROR', $result->errorCode);
        self::assertNotSame('', $result->debugOutput);
    }

    public function testDockerSandboxInvalidErrorCodeMapsToRuntimeException(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => ['allowed' => false, 'errorCode' => 'SANDBOX_BAD'],
        );

        $rule = new CustomRule(['chaos' => 'return true;'], $driver);

        $this->expectException(SandboxRuntimeException::class);

        $rule->evaluate(['handler' => 'chaos', 'args' => []], $this->edge(), $this->state());
    }

    public function testDockerSandboxReportsInternalFailure(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => 'invalid',
        );

        $result = $driver->execute('return true;', $this->sandboxContext());

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_INTERNAL_FAILURE', $result->errorCode);
        self::assertNotSame('', $result->debugOutput);
    }

    public function testDockerSandboxInternalFailureMapsToUnavailableException(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static fn () => new SandboxResult(false, 'SANDBOX_INTERNAL_FAILURE', 'boom'),
        );

        $rule = new CustomRule(['chaos' => 'return true;'], $driver);

        $this->expectException(SandboxDriverUnavailableException::class);

        $rule->evaluate(['handler' => 'chaos', 'args' => []], $this->edge(), $this->state());
    }

    /**
     * @return array<string, mixed>
     */
    private function sandboxContext(): array
    {
        return [
            'context' => [],
            'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
            'node' => ['id' => 1],
            'args' => [],
        ];
    }

    private function edge(): Edge
    {
        return new Edge(1, 1, 2);
    }

    private function state(): SessionState
    {
        return new SessionState('1', 1, new Context(), new History(), 0, 0, 0, flowId: 1);
    }
}
