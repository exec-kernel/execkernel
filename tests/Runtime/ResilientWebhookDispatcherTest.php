<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Webhooks\DefaultWebhookIdempotencyKeyGenerator;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcherConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitBreakerConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookClockInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookIdempotencyConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookRequest;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryExceededException;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryPolicy;
use ExecKernel\Infrastructure\Webhooks\WebhookSleeperInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookTimeoutException;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportResponse;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitOpenException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ResilientWebhookDispatcherTest extends TestCase
{
    public function testRetriesOnServerErrorsThenSucceeds(): void
    {
        $transport = new SequenceTransport([
            new WebhookTransportResponse(500, 'fail'),
            new WebhookTransportResponse(502, 'fail'),
            new WebhookTransportResponse(204, ''),
        ]);

        $dispatcher = $this->buildDispatcher($transport);

        $dispatcher->dispatch(
            ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
            ['event' => 'execkernel.node.enter'],
        );

        self::assertSame(3, $transport->attempts);
    }

    public function testTimeoutIsRetriedAndIdempotencyKeyIsStable(): void
    {
        $transport = new SequenceTransport([
            new WebhookTimeoutException('timeout'),
            new WebhookTransportResponse(200, ''),
        ]);

        $dispatcher = $this->buildDispatcher($transport, maxAttempts: 2);

        $dispatcher->dispatch(
            ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
            ['event' => 'execkernel.node.enter', 'session_id' => 'sess-1'],
        );

        self::assertSame(2, $transport->attempts);
        self::assertCount(2, $transport->requests);
        self::assertArrayHasKey('Idempotency-Key', $transport->requests[0]->headers);
        self::assertSame(
            $transport->requests[0]->headers['Idempotency-Key'],
            $transport->requests[1]->headers['Idempotency-Key'],
        );
    }

    public function testCircuitBreakerTransitionsWithWebhookSpecificError(): void
    {
        $transport = new SequenceTransport([
            new WebhookTransportResponse(500, 'fail'),
            new WebhookTransportResponse(204, ''),
            new WebhookTransportResponse(204, ''),
        ]);
        $clock = new MutableWebhookClock(0);

        $dispatcher = $this->buildDispatcher(
            $transport,
            maxAttempts: 1,
            clock: $clock,
            circuitBreaker: new WebhookCircuitBreakerConfig(1, 1000, 1),
        );

        try {
            $dispatcher->dispatch(
                ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
                ['event' => 'execkernel.node.enter'],
            );
            self::fail('Se esperaba una excepción por reintentos agotados.');
        } catch (WebhookRetryExceededException) {
        }

        self::assertSame(1, $transport->attempts);

        try {
            $dispatcher->dispatch(
                ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
                ['event' => 'execkernel.node.enter'],
            );
            self::fail('Se esperaba el circuit breaker abierto.');
        } catch (WebhookCircuitOpenException $exception) {
            self::assertSame('Webhook circuit is open.', $exception->getMessage());
        }

        self::assertSame(1, $transport->attempts);

        $clock->setNowMs(1000);

        $dispatcher->dispatch(
            ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
            ['event' => 'execkernel.node.enter'],
        );

        self::assertSame(2, $transport->attempts);

        $dispatcher->dispatch(
            ['url' => 'https://example.test/hook', 'events' => ['execkernel.node.enter']],
            ['event' => 'execkernel.node.enter'],
        );

        self::assertSame(3, $transport->attempts);
    }

    private function buildDispatcher(
        SequenceTransport $transport,
        int $maxAttempts = 3,
        ?WebhookClockInterface $clock = null,
        ?WebhookCircuitBreakerConfig $circuitBreaker = null,
    ): ResilientWebhookDispatcher
    {
        $clock = $clock ?? new FixedWebhookClock(0);
        $circuitBreaker = $circuitBreaker ?? new WebhookCircuitBreakerConfig(3, 1000, 1);

        $config = new ResilientWebhookDispatcherConfig(
            new WebhookRetryPolicy($maxAttempts, 0, 2.0, 0),
            500,
            $circuitBreaker,
            new WebhookIdempotencyConfig(true, 'Idempotency-Key', new DefaultWebhookIdempotencyKeyGenerator()),
        );

        return new ResilientWebhookDispatcher($config, $transport, $clock, new NoopWebhookSleeper());
    }
}

final class SequenceTransport implements WebhookTransportInterface
{
    /**
     * @var list<WebhookTransportResponse|Throwable>
     */
    private array $queue;

    /**
     * @var list<WebhookRequest>
     */
    public array $requests = [];

    public int $attempts = 0;

    /**
     * @param list<WebhookTransportResponse|Throwable> $queue
     */
    public function __construct(array $queue)
    {
        $this->queue = $queue;
    }

    public function send(WebhookRequest $request): WebhookTransportResponse
    {
        $this->attempts++;
        $this->requests[] = $request;

        $next = array_shift($this->queue);
        if ($next instanceof Throwable) {
            throw $next;
        }

        if ($next instanceof WebhookTransportResponse) {
            return $next;
        }

        throw new RuntimeException('No hay respuesta configurada.');
    }
}

final class FixedWebhookClock implements WebhookClockInterface
{
    public function __construct(private int $nowMs)
    {
    }

    public function nowMs(): int
    {
        return $this->nowMs;
    }
}

final class MutableWebhookClock implements WebhookClockInterface
{
    public function __construct(private int $nowMs)
    {
    }

    public function nowMs(): int
    {
        return $this->nowMs;
    }

    public function setNowMs(int $nowMs): void
    {
        $this->nowMs = $nowMs;
    }
}

final class NoopWebhookSleeper implements WebhookSleeperInterface
{
    public function sleepMs(int $milliseconds): void
    {
    }
}
