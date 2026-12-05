<?php

declare(strict_types=1);

use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use PHPUnit\Framework\TestCase;

final class DtoTest extends TestCase
{
    public function testSessionStateIsImmutable(): void
    {
        $payload = new NodePayloadDTO(nodeId: 1, title: 't', subtitle: 's', description: 'd', edges: []);
        $state = new SessionStateDTO('sid', 1, ['foo' => 'bar'], [1, 2], false, $payload);

        $this->assertSame('sid', $state->sessionId);
        $this->assertSame(1, $state->nodeId);
        $this->assertSame(['foo' => 'bar'], $state->context);
        $this->assertSame([1, 2], $state->history);
        $this->assertFalse($state->isTerminal);
        $this->assertSame($payload, $state->payload);
    }

    public function testTerminalPayloadIsSupported(): void
    {
        $payload = new TerminalPayloadDTO(nodeId: 3, outputs: [['code' => 'done']]);
        $state = new SessionStateDTO('sid', 3, [], [], true, $payload);

        $this->assertTrue($state->isTerminal);
        $this->assertSame($payload, $state->payload);
    }
}
