<?php

declare(strict_types=1);

use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Infrastructure\Sandbox\DockerIsolatedDriver;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class SandboxDriverTest extends TestCase
{
    public function testExecutesCustomRuleSuccessfully(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return $api->context->get("value") === 10;',
            [
                'context' => ['value' => 10],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'now' => 1_700_000_000,
                'args' => [],
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    public function testRejectsInvalidReturnType(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return "nope";',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_INVALID_RETURN', $result->errorCode);
    }

    public function testProvidesMetadataAndLabelsThroughSandboxApi(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return $api->node->metadata("es")["title"] === "Inicio"'
            . ' && $api->edge->label("es")["text"] === "Continuar";',
            [
                'context' => [],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'sandbox_context' => [
                    'node_metadata' => [
                        'es' => [
                            'title' => 'Inicio',
                            'subtitle' => null,
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                    'edge_labels' => [
                        'es' => [
                            'text' => 'Continuar',
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                ],
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    public function testMissingMetadataReturnsRuntimeError(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return $api->node->metadata("fr")["title"] === "Missing";',
            [
                'context' => [],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'sandbox_context' => [
                    'node_metadata' => [
                        'es' => [
                            'title' => 'Inicio',
                            'subtitle' => null,
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                    'edge_labels' => [],
                ],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_RUNTIME_ERROR', $result->errorCode);
    }

    public function testMissingLabelReturnsRuntimeError(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return $api->edge->label("fr")["text"] === "Missing";',
            [
                'context' => [],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'sandbox_context' => [
                    'node_metadata' => [],
                    'edge_labels' => [
                        'es' => [
                            'text' => 'Continuar',
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                ],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_RUNTIME_ERROR', $result->errorCode);
    }

    public function testDetectsSecurityViolation(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return exec("ls");',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_SECURITY_VIOLATION', $result->errorCode);
    }

    public function testDetectsFilesystemSecurityViolation(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return file_exists("/etc/passwd");',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_SECURITY_VIOLATION', $result->errorCode);
    }

    public function testDetectsSocketSecurityViolation(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return stream_socket_client("tcp://127.0.0.1:80");',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_SECURITY_VIOLATION', $result->errorCode);
    }

    public function testTimeoutReturnsSandboxTimeout(): void
    {
        $driver = new PHPDisabledFunctionsDriver(10);

        $result = $driver->execute(
            'while (true) { }',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_TIMEOUT', $result->errorCode);
    }

    public function testNowIsExposedInPhpSandboxApi(): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            'return $api->now() === 1_700_000_000;',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
                'now' => 1_700_000_000,
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    /**
     * @dataProvider forbiddenInvocationProvider
     */
    public function testPhpSandboxRejectsForbiddenInvocations(string $code): void
    {
        $driver = new PHPDisabledFunctionsDriver(50);

        $result = $driver->execute(
            $code,
            [
                'context' => ['value' => 10],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'now' => 1_700_000_000,
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_SECURITY_VIOLATION', $result->errorCode);
    }

    public function testFiberTimeoutDriverExecutesRule(): void
    {
        $driver = new FiberTimeoutDriver();

        self::assertInstanceOf(SandboxDriverInterface::class, $driver);

        $result = $driver->execute(
            'return true;',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    public function testFiberTimeoutDriverAllowsApiAccessors(): void
    {
        $driver = new FiberTimeoutDriver();

        $result = $driver->execute(
            'return $api->context->get("value") === 10'
            . ' && $api->edge->id() === 1'
            . ' && $api->node->id() === 1;',
            [
                'context' => ['value' => 10],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'now' => 1_700_000_000,
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    public function testNowIsExposedInFiberSandboxApi(): void
    {
        $driver = new FiberTimeoutDriver();

        $result = $driver->execute(
            'return $api->now() === 1_700_000_000;',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
                'now' => 1_700_000_000,
            ],
        );

        self::assertTrue($result->allowed);
        self::assertNull($result->errorCode);
    }

    /**
     * @dataProvider forbiddenInvocationProvider
     */
    public function testFiberTimeoutDriverRejectsForbiddenInvocations(string $code): void
    {
        $driver = new FiberTimeoutDriver();

        $result = $driver->execute(
            $code,
            [
                'context' => ['value' => 10],
                'edge' => ['id' => 1, 'from' => 1, 'to' => 2],
                'node' => ['id' => 1],
                'args' => [],
                'now' => 1_700_000_000,
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_SECURITY_VIOLATION', $result->errorCode);
    }

    public function testDockerIsolatedDriverReportsUnavailableBackend(): void
    {
        $driver = new DockerIsolatedDriver();

        self::assertInstanceOf(SandboxDriverInterface::class, $driver);

        $result = $driver->execute(
            'return true;',
            [
                'context' => [],
                'edge' => [],
                'node' => [],
                'args' => [],
            ],
        );

        self::assertFalse($result->allowed);
        self::assertSame('SANDBOX_INTERNAL_FAILURE', $result->errorCode);
        self::assertNotSame('', $result->debugOutput);
    }

    public static function forbiddenInvocationProvider(): array
    {
        return [
            'constructor' => ['return new stdClass() !== null;'],
            'static-call' => ['return DateTime::createFromFormat("Y-m-d", "2024-01-01") !== false;'],
            'call-user-func' => ['return call_user_func("strlen", "test") === 4;'],
            'variable-call' => ['$fn = "strlen"; return $fn("test") === 4;'],
            'global-statement' => ['global $value; return $value === 1;'],
            'globals-array' => ['return isset($GLOBALS["value"]);'],
            'context-variable' => ['return $context->get("value") === 10;'],
            'edge-variable' => ['return $edge->id() === 1;'],
            'node-variable' => ['return $node->id() === 1;'],
            'now-variable' => ['return $now === 1_700_000_000;'],
        ];
    }
}
