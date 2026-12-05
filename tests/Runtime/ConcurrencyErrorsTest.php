<?php

declare(strict_types=1);

use ExecKernel\Exception\ConcurrentNavigationException;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConcurrencyErrorsTest extends TestCase
{
    public function testLockNotAcquiredExceptionProvidesEkCodeAndContext(): void
    {
        $exception = new SessionLockNotAcquiredException('session-123', 'session:123:lock', 5);

        self::assertSame('EK-LOCK-001', $exception->ekCode);
        self::assertSame(
            [
                'session_id' => 'session-123',
                'lock_key' => 'session:123:lock',
                'ttl_seconds' => 5,
            ],
            $exception->context,
        );
    }

    public function testSessionPersistenceConflictExceptionProvidesEkCodeAndContext(): void
    {
        $exception = new SessionPersistenceConflictException('session-123', 'hash-old', 'hash-new');

        self::assertSame('EK-STATE-007', $exception->ekCode);
        self::assertSame(
            [
                'session_id' => 'session-123',
                'expected_hash' => 'hash-old',
                'actual_hash' => 'hash-new',
            ],
            $exception->context,
        );
    }

    public function testConcurrentNavigationExceptionProvidesEkCodeAndContext(): void
    {
        $exception = new ConcurrentNavigationException('session-123', 42);

        self::assertSame('EK-RACE-001', $exception->ekCode);
        self::assertSame(
            [
                'session_id' => 'session-123',
                'edge_id' => 42,
            ],
            $exception->context,
        );
    }
}
