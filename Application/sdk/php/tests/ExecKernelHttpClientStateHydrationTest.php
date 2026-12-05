<?php

declare(strict_types=1);

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\TerminalPayloadDTO;
use PHPUnit\Framework\TestCase;

final class ExecKernelHttpClientStateHydrationTest extends TestCase
{
    public function testHydrateStateMergesSessionIdAndPayloadFromTopLevel(): void
    {
        $client = new ExecKernelHttpClient(
            new Config('https://example.com'),
            new StubStateTransport([
                'status' => 200,
                'body' => [
                    'session_id' => 'session-1',
                    'state' => [
                        'flow_id' => 99,
                        'current_node' => 5,
                        'context' => [],
                        'history' => [],
                    ],
                    'payload' => [
                        'type' => 'terminal',
                        'node_id' => 5,
                        'outputs' => [
                            ['type' => 'redirect', 'url' => 'https://example.com'],
                        ],
                    ],
                ],
            ])
        );

        $state = $client->start('flow');

        $this->assertSame('session-1', $state->sessionId);
        $this->assertSame(5, $state->nodeId);
        $this->assertTrue($state->isTerminal);
        $this->assertInstanceOf(TerminalPayloadDTO::class, $state->payload);
    }
}

final class StubStateTransport implements TransportInterface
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
