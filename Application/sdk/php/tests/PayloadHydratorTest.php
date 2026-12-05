<?php

declare(strict_types=1);

use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Serializer\PayloadHydrator;
use PHPUnit\Framework\TestCase;

final class PayloadHydratorTest extends TestCase
{
    public function testHydrateNodePayloadReadsSnakeCaseNodeId(): void
    {
        $hydrator = new PayloadHydrator();

        $state = $hydrator->hydrateSessionState($this->baseSessionPayload([
            'node_id' => 12,
            'title' => 'Title',
            'subtitle' => 'Subtitle',
            'description' => 'Description',
            'edges' => [],
        ]));

        $this->assertInstanceOf(NodePayloadDTO::class, $state->payload);
        $this->assertSame(12, $state->payload->nodeId);
    }

    public function testHydrateNodePayloadReadsCamelCaseNodeIdFallback(): void
    {
        $hydrator = new PayloadHydrator();

        $state = $hydrator->hydrateSessionState($this->baseSessionPayload([
            'nodeId' => 13,
            'title' => 'Title',
            'subtitle' => 'Subtitle',
            'description' => 'Description',
            'edges' => [],
        ]));

        $this->assertInstanceOf(NodePayloadDTO::class, $state->payload);
        $this->assertSame(13, $state->payload->nodeId);
    }

    public function testHydrateTerminalPayloadReadsSnakeCaseNodeId(): void
    {
        $hydrator = new PayloadHydrator();

        $state = $hydrator->hydrateSessionState($this->baseSessionPayload([
            'node_id' => 21,
            'outputs' => [
                ['type' => 'redirect', 'url' => 'https://example.com'],
            ],
        ]));

        $this->assertInstanceOf(TerminalPayloadDTO::class, $state->payload);
        $this->assertSame(21, $state->payload->nodeId);
    }

    public function testHydrateTerminalPayloadReadsCamelCaseNodeIdFallback(): void
    {
        $hydrator = new PayloadHydrator();

        $state = $hydrator->hydrateSessionState($this->baseSessionPayload([
            'nodeId' => 22,
            'outputs' => [
                ['type' => 'redirect', 'url' => 'https://example.com'],
            ],
        ]));

        $this->assertInstanceOf(TerminalPayloadDTO::class, $state->payload);
        $this->assertSame(22, $state->payload->nodeId);
    }

    public function testHydrateSessionStateUsesCurrentNodeAndPayloadType(): void
    {
        $hydrator = new PayloadHydrator();

        $state = $hydrator->hydrateSessionState([
            'session_id' => 'session-2',
            'flow_id' => 99,
            'current_node' => 7,
            'context' => [],
            'history' => [],
            'payload' => [
                'type' => 'terminal',
                'node_id' => 7,
                'outputs' => [
                    ['type' => 'redirect', 'url' => 'https://example.com'],
                ],
            ],
        ]);

        $this->assertSame('session-2', $state->sessionId);
        $this->assertSame(7, $state->nodeId);
        $this->assertTrue($state->isTerminal);
        $this->assertInstanceOf(TerminalPayloadDTO::class, $state->payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function baseSessionPayload(array $payload): array
    {
        return [
            'session_id' => 'session-1',
            'node_id' => $payload['node_id'] ?? $payload['nodeId'],
            'context' => [],
            'history' => [],
            'is_terminal' => array_key_exists('outputs', $payload),
            'payload' => $payload,
        ];
    }
}
