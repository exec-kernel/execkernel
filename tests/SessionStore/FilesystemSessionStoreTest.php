<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\FilesystemSessionStore;
use PHPUnit\Framework\TestCase;

final class FilesystemSessionStoreTest extends TestCase
{
    public function testFilesystemSessionStorePersistsAndLoadsSessions(): void
    {
        $directory = sys_get_temp_dir() . '/execkernel_sessions_' . bin2hex(random_bytes(4));
        $store = new FilesystemSessionStore($directory);
        $state = new SessionState(
            '101',
            7,
            new Context(['lang' => 'es']),
            new History([3], [1, 7]),
            1700000000,
            1700000010,
            1700000010,
            flowId: 101,
        );

        $result = $store->save('session-1', $state);

        self::assertTrue($result->persisted);

        $loaded = $store->load('session-1');

        self::assertInstanceOf(SessionState::class, $loaded);
        self::assertSame($state->flowId, $loaded->flowId);
        self::assertSame($state->currentNodeId, $loaded->currentNodeId);
        self::assertSame($state->context->all(), $loaded->context->all());

        $store->delete('session-1');
        self::assertNull($store->load('session-1'));

        rmdir($directory);
    }

    public function testFilesystemSessionStoreReturnsNullForMissingSession(): void
    {
        $directory = sys_get_temp_dir() . '/execkernel_sessions_' . bin2hex(random_bytes(4));
        $store = new FilesystemSessionStore($directory);

        self::assertNull($store->load('missing'));

        rmdir($directory);
    }
}
