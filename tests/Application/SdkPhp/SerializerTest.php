<?php

declare(strict_types=1);

use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Serializer\StateSerializer;
use PHPUnit\Framework\TestCase;

final class SerializerTest extends TestCase
{
    public function testEncodeAndDecode(): void
    {
        $state = new SessionStateDTO('abc', 10, ['lang' => 'es'], [], true, new TerminalPayloadDTO(10, [['code' => 'END']]));
        $json = StateSerializer::encode($state);

        $decoded = StateSerializer::decode($json);

        $this->assertSame($state->sessionId, $decoded->sessionId);
        $this->assertSame($state->nodeId, $decoded->nodeId);
        $this->assertEquals($state->payload, $decoded->payload);
    }
}
