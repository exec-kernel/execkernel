<?php

declare(strict_types=1);

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\Exceptions\ExecKernelRemoteErrorException;
use PHPUnit\Framework\TestCase;

final class ExecKernelHttpClientErrorMappingTest extends TestCase
{
    public function testNestedErrorPayloadMapsContextAndHint(): void
    {
        $client = new ExecKernelHttpClient(
            new Config('https://example.com'),
            new StubTransport([
                'status' => 400,
                'body' => [
                    'error' => [
                        'ek_code' => 'EK-EDGE-400',
                        'message' => 'Invalid edge',
                        'context' => ['edge_id' => 12],
                        'hint' => 'Use another edge',
                    ],
                ],
            ])
        );

        try {
            $client->start('flow');
            $this->fail('Expected exception was not thrown.');
        } catch (ExecKernelException $exception) {
            $this->assertInstanceOf(ExecKernelRemoteErrorException::class, $exception);
            $this->assertSame('EK-EDGE-400', $exception->code());
            $this->assertSame(['http' => 400, 'edge_id' => 12, 'hint' => 'Use another edge'], $exception->details());
            $this->assertSame('Use another edge', $exception->hint());
        }
    }

    public function testTopLevelErrorPayloadMapsEkCode(): void
    {
        $client = new ExecKernelHttpClient(
            new Config('https://example.com'),
            new StubTransport([
                'status' => 409,
                'body' => [
                    'error' => true,
                    'ek_code' => 'EK-CYCLE-001',
                    'message' => 'Cycle detected',
                    'context' => ['edge_id' => 22],
                ],
            ])
        );

        try {
            $client->start('flow');
            $this->fail('Expected exception was not thrown.');
        } catch (ExecKernelException $exception) {
            $this->assertInstanceOf(ExecKernelInvalidStateException::class, $exception);
            $this->assertSame('EK-CYCLE-001', $exception->code());
            $this->assertSame(['http' => 409, 'edge_id' => 22], $exception->details());
        }
    }

    public function testSlimErrorEnvelopePreservesCodeAndTraceDetails(): void
    {
        $client = new ExecKernelHttpClient(
            new Config('https://example.com'),
            new StubTransport([
                'status' => 400,
                'body' => ['error' => [
                    'code' => 'EK-INPUT-400',
                    'message' => 'Invalid request',
                    'details' => ['http' => 400, 'trace_id' => 'trace-slim'],
                ]],
            ])
        );

        try {
            $client->start('flow');
            self::fail('Expected exception was not thrown.');
        } catch (ExecKernelException $exception) {
            self::assertSame('EK-INPUT-400', $exception->code());
            self::assertSame(['http' => 400, 'trace_id' => 'trace-slim'], $exception->details());
        }
    }

    public function testFallbacksToExternalErrorCode(): void
    {
        $client = new ExecKernelHttpClient(
            new Config('https://example.com'),
            new StubTransport([
                'status' => 500,
                'body' => [
                    'error' => true,
                    'message' => 'SQL error',
                ],
            ])
        );

        try {
            $client->start('flow');
            $this->fail('Expected exception was not thrown.');
        } catch (ExecKernelException $exception) {
            $this->assertInstanceOf(ExecKernelRemoteErrorException::class, $exception);
            $this->assertSame('EK-EXTERNAL-000', $exception->code());
        }
    }
}

final class StubTransport implements TransportInterface
{
    /**
     * @param array{status:int,body:array<string,mixed>} $response
     */
    public function __construct(private array $response)
    {
    }

    public function request(string $method, string $uri, array $payload = [], array $headers = []): array
    {
        return $this->response;
    }
}
