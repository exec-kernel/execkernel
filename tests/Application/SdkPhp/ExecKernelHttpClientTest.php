<?php

declare(strict_types=1);

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use PHPUnit\Framework\TestCase;

final class ExecKernelHttpClientTest extends TestCase
{
    public function testStartHydratesSessionState(): void
    {
        $transport = new FakeTransport([
            [
                'status' => 200,
                'body' => [
                    'state' => [
                        'session_id' => 's1',
                        'node_id' => 1,
                        'context' => [],
                        'history' => [],
                        'is_terminal' => false,
                    ],
                ],
            ],
        ]);

        $client = new ExecKernelHttpClient(new Config('https://example.test'), $transport);
        $state = $client->start('demo');

        $this->assertInstanceOf(SessionStateDTO::class, $state);
        $this->assertSame('s1', $state->sessionId);
        $this->assertSame(1, $state->nodeId);
        $this->assertFalse($state->isTerminal);
    }

    public function testRemoteErrorIsMapped(): void
    {
        $transport = new FakeTransport([
            [
                'status' => 400,
                'body' => [
                    'error' => [
                        'code' => 'EK-SESSION-001',
                        'message' => 'Session not found',
                    ],
                ],
            ],
        ]);

        $client = new ExecKernelHttpClient(new Config('https://example.test'), $transport);

        $this->expectException(ExecKernelInvalidStateException::class);
        $client->start('demo');
    }

    public function testDestroyReturnsFlag(): void
    {
        $transport = new FakeTransport([
            [
                'status' => 200,
                'body' => ['deleted' => true],
            ],
        ]);

        $client = new ExecKernelHttpClient(new Config('https://example.test'), $transport);

        $this->assertTrue($client->destroy('s1'));
    }
}

/**
 * @implements TransportInterface
 */
final class FakeTransport implements TransportInterface
{
    /**
     * @param array<int, array{status:int,body:array<string,mixed>}> $responses
     */
    public function __construct(private array $responses)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function request(string $method, string $uri, array $payload = [], array $headers = []): array
    {
        $response = array_shift($this->responses);
        if ($response === null) {
            return ['status' => 200, 'body' => []];
        }

        return $response;
    }
}
