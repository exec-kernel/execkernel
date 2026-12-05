<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\InvalidSessionStateException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class ContextArrayPolicyTest extends TestCase
{
    public function testContextRejectsArraysByDefault(): void
    {
        $this->expectException(InvalidSessionStateException::class);

        new Context(['payload' => ['nested' => 'value']]);
    }

    public function testContextAllowsArraysWhenPolicyEnabled(): void
    {
        $policy = new ContextValidationPolicy(allowArrays: true);
        $context = new Context(['payload' => ['nested' => 'value']], $policy);

        self::assertSame(['payload' => ['nested' => 'value']], $context->all());
    }
}
