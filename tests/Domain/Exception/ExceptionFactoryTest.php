<?php

declare(strict_types=1);

use ExecKernel\Exception\ExceptionFactory;
use ExecKernel\Exception\GenericExecKernelException;
use ExecKernel\Exception\EdgeReuseException;
use ExecKernel\Exception\InvalidEdgeSelectionException;
use ExecKernel\Exception\MissingRootException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class ExceptionFactoryTest extends TestCase
{
    public function testFromCodeCreatesConcreteException(): void
    {
        $factory = new ExceptionFactory();

        $exception = $factory->fromCode('EK-CYCLE-001', ['edge_id' => 10]);

        self::assertInstanceOf(EdgeReuseException::class, $exception);
        self::assertSame('EK-CYCLE-001', $exception->ekCode);
        self::assertSame(['edge_id' => 10], $exception->context);
    }

    public function testFromArrayMapsContextToExpectedException(): void
    {
        $factory = new ExceptionFactory();

        $exception = $factory->fromArray([
            'code' => 'EK-SELECT-001',
            'context' => ['edge_id' => 3, 'node_id' => 4],
        ]);

        self::assertInstanceOf(InvalidEdgeSelectionException::class, $exception);
        self::assertSame(['edge_id' => 3, 'node_id' => 4], $exception->context);
    }

    public function testCycleBreakerViolationRetainsItsDistinctContract(): void
    {
        $factory = new ExceptionFactory();
        $cycle = $factory->fromCode('EK-SEC-CYC-001', ['edge_id' => 10]);
        $reuse = $factory->fromCode('EK-CYCLE-001', ['edge_id' => 10]);

        self::assertInstanceOf(\ExecKernel\Exception\CycleBreakerViolationException::class, $cycle);
        self::assertSame('EK-SEC-CYC-001', $cycle->ekCode);
        self::assertSame('Edge repeated in the session.', $cycle->getMessage());
        self::assertSame(['edge_id' => 10], $cycle->context);
        self::assertSame('BLOCKER', $cycle->severity);
        self::assertSame(409, $cycle->httpStatus());
        self::assertInstanceOf(\ExecKernel\Exception\EdgeReuseException::class, $reuse);
        self::assertSame('EK-CYCLE-001', $reuse->ekCode);
        self::assertNotInstanceOf(\ExecKernel\Exception\CycleBreakerViolationException::class, $reuse);
    }

    public function testUnknownCodeFallsBackToGenericException(): void
    {
        $factory = new ExceptionFactory();

        $exception = $factory->fromArray([
            'code' => 'EK-UNKNOWN-999',
            'message' => 'Custom error',
            'severity' => 'warning',
            'hint' => 'Reintentar más tarde.',
            'context' => ['source' => 'remote'],
        ]);

        self::assertInstanceOf(GenericExecKernelException::class, $exception);
        self::assertSame('EK-UNKNOWN-999', $exception->ekCode);
        self::assertSame('Custom error', $exception->getMessage());
        self::assertSame('WARNING', $exception->severity);
        self::assertSame('Reintentar más tarde.', $exception->hint);
        self::assertSame(['source' => 'remote'], $exception->context);
    }

    public function testFromCodeCreatesMissingRootException(): void
    {
        $factory = new ExceptionFactory();

        $exception = $factory->fromCode('EK-GRAPH-001');

        self::assertInstanceOf(MissingRootException::class, $exception);
        self::assertSame('EK-GRAPH-001', $exception->ekCode);
    }
}
