<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\ContextLimitExceededException;
use ExecKernel\Exception\InvalidContextKeyException;
use ExecKernel\Exception\InvalidSessionStateException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ContextTest extends TestCase
{
    public function testContextGetAndDefault(): void
    {
        $context = new Context(['age' => 18]);

        self::assertSame(18, $context->get('age'));
        self::assertSame('fallback', $context->get('missing', 'fallback'));
    }

    public function testContextWithIsImmutable(): void
    {
        $context = new Context(['age' => 18]);
        $updated = $context->with('age', 19)->with('country', 'ES');

        self::assertSame(['age' => 18], $context->all());
        self::assertSame(['age' => 19, 'country' => 'ES'], $updated->all());
        self::assertNotSame($context, $updated);
    }

    public function testContextMergeOverridesValues(): void
    {
        $base = new Context(['age' => 18, 'country' => 'ES']);
        $incoming = new Context(['age' => 20, 'city' => 'Madrid']);

        $merged = $base->merge($incoming);

        self::assertSame(['age' => 20, 'country' => 'ES', 'city' => 'Madrid'], $merged->all());
        self::assertSame(['age' => 18, 'country' => 'ES'], $base->all());
    }

    public function testContextRejectsPayloadsThatExceedBudget(): void
    {
        $values = [];

        for ($i = 0; $i <= PerformanceBudget::CONTEXT_MAX_ENTRIES; $i++) {
            $values['key_' . $i] = $i;
        }

        $this->expectException(ContextLimitExceededException::class);

        new Context($values);
    }

    public function testContextWithKeepsOriginalInstanceWhenLimitIsExceeded(): void
    {
        $values = [];

        for ($i = 0; $i < PerformanceBudget::CONTEXT_MAX_ENTRIES; $i++) {
            $values['key_' . $i] = $i;
        }

        $context = new Context($values);

        try {
            $context->with('overflow', 'value');
            self::fail('Expected ContextLimitExceededException to be thrown.');
        } catch (ContextLimitExceededException $exception) {
            self::assertSame('EK-PERF-003', $exception->ekCode);
            self::assertSame(PerformanceBudget::CONTEXT_MAX_ENTRIES + 1, $exception->context['entries']);
            self::assertSame(PerformanceBudget::CONTEXT_MAX_ENTRIES, $exception->context['max_entries']);
            self::assertSame('context', $exception->context['payload_type']);
            self::assertCount(PerformanceBudget::CONTEXT_MAX_ENTRIES, $context->all());
            self::assertArrayNotHasKey('overflow', $context->all());
        }
    }

    public function testContextRejectsReservedKeys(): void
    {
        $this->expectException(InvalidContextKeyException::class);

        new Context(['_execkernel' => 'blocked']);
    }

    public function testContextRejectsKeysOutsideWhitelist(): void
    {
        $policy = new ContextValidationPolicy(
            maxDepth: PerformanceBudget::CONTEXT_MAX_DEPTH,
            keyWhitelist: ['allowed_key'],
        );

        $this->expectException(InvalidContextKeyException::class);

        new Context(['allowed_key' => true, 'blocked_key' => false], $policy);
    }

    public function testContextRejectsInvalidValueTypes(): void
    {
        $this->expectException(InvalidSessionStateException::class);

        new Context(['payload' => new stdClass()]);
    }

    public function testContextRejectsValuesThatExceedDepth(): void
    {
        $depth = PerformanceBudget::CONTEXT_MAX_DEPTH + 1;
        $nested = 'value';

        for ($i = 0; $i < $depth; $i++) {
            $nested = ['level' . $i => $nested];
        }

        $this->expectException(InvalidSessionStateException::class);

        $policy = new ContextValidationPolicy(allowArrays: true);

        new Context(['payload' => $nested], $policy);
    }
}
