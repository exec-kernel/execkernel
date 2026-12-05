<?php

declare(strict_types=1);

use ExecKernel\Exceptions\ExecKernelException;
use PHPUnit\Framework\TestCase;

final class ExecKernelExceptionTest extends TestCase
{
    public function testIsCodeMatchesPrefix(): void
    {
        $exception = new ExecKernelException('EK-CYCLE-001', 'Cycle detected');

        $this->assertTrue($exception->isCode('EK-CYCLE'));
        $this->assertFalse($exception->isCode('EK-NODE'));
    }
}
