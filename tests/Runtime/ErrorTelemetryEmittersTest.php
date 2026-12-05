<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernelEvent;
use ExecKernel\Domain\Engine\ExecKernelEventType;
use ExecKernel\Observability\OpenTelemetryErrorEmitter;
use ExecKernel\Observability\PsrLoggerErrorTelemetryEmitter;
use ExecKernel\Observability\SDKEventBridgeEmitter;
use ExecKernel\Observability\WebhookErrorEmitter;
use ExecKernel\Observability\LoggerAdapterInterface;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use OpenTelemetry\Context\ImplicitContextKeyedInterface;
use OpenTelemetry\Context\ScopeInterface;
use PHPUnit\Framework\TestCase;

final class ErrorTelemetryEmittersTest extends TestCase
{
    public function testPsrLoggerEmitterSanitizesContext(): void
    {
        $logger = new InMemoryLoggerAdapter();
        $emitter = new PsrLoggerErrorTelemetryEmitter($logger);

        $emitter->emit([
            'error_code' => 'ek-rule-003',
            'message' => 'Blocked edge',
            'severity' => 'WARNING',
            'flow_id' => '7',
            'session_id' => 'sess-123',
            'context' => [
                'value' => new stdClass(),
                'nested' => ['invalid' => fopen('php://memory', 'r')],
            ],
        ]);

        $entry = $logger->last();
        self::assertSame('warning', $entry['level']);
        self::assertSame('[EK-RULE-003] ExecKernel error', $entry['message']);
        self::assertArrayNotHasKey('trace_id',$entry['context']);
        self::assertArrayNotHasKey('context',$entry['context']);
        self::assertArrayNotHasKey('flow_id',$entry['context']);
    }

    public function testSdkEventBridgeEmitterPublishesEngineError(): void
    {
        $bridge = new InMemoryEventBridge();
        $emitter = new SDKEventBridgeEmitter($bridge);

        $emitter->emit([
            'error_code' => 'EK-RUN-002',
            'message' => 'Context corrupted',
            'severity' => 'error',
            'flow_id' => 3,
            'session_id' => 'sess-sdk',
            'timestamp' => '2024-12-01T00:00:00Z',
            'context' => ['object' => new stdClass()],
        ]);

        $event = $bridge->last();
        self::assertInstanceOf(ExecKernelEvent::class, $event);
        self::assertSame(ExecKernelEventType::ENGINE_ERROR, $event->type);
        self::assertSame('sess-sdk', $event->sessionId);
        self::assertSame(strtotime('2024-12-01T00:00:00Z'), $event->timestamp);
        self::assertSame('EK-RUN-002', $event->data['error_code']);
        self::assertArrayNotHasKey('context',$event->data);
        self::assertArrayNotHasKey('trace_id',$event->data);
    }

    public function testWebhookErrorEmitterUsesTransport(): void
    {
        $transport = new RecordingWebhookTransport();
        $emitter = new WebhookErrorEmitter('https://telemetry.example/ingest', ['X-Test' => '1'], 1.0, $transport);

        $emitter->emit([
            'error_code' => 'ek-web-001',
            'message' => 'Webhook failed',
            'session_id' => 'sess-web',
            'span_id' => 321,
            'context' => [
                'obj' => new stdClass(),
                'nested' => ['inner' => new stdClass(), 'count' => 1],
            ],
        ]);

        $payload = json_decode($transport->payload, true);
        self::assertSame('EK-WEB-001', $payload['error_code']);
        self::assertArrayNotHasKey('trace_id',$payload);
        self::assertArrayNotHasKey('span_id',$payload);
        self::assertArrayNotHasKey('context',$payload);
        self::assertSame('https://telemetry.example/ingest', $transport->endpoint);
        self::assertSame('application/json', $transport->headers['Content-Type']);
    }

    public function testOpenTelemetryErrorEmitterBuildsSpanAttributes(): void
    {
        $tracer = new InMemoryTracer();
        $emitter = new OpenTelemetryErrorEmitter($tracer);

        $emitter->emit([
            'error_code' => 'EK-RUN-002',
            'message' => 'Context corrupted',
            'severity' => 'FATAL',
            'flow_id' => 4,
            'trace_id' => '1234567890abcdef1234567890abcdef',
            'span_id' => '1234567890abcdef',
            'context' => [
                'detail' => [
                    'value' => 'x',
                    'ignored' => new stdClass(),
                ],
            ],
        ]);

        $builder = $tracer->builder;
        self::assertInstanceOf(InMemorySpanBuilder::class, $builder);
        $span = $builder->span;
        self::assertInstanceOf(InMemorySpan::class, $span);

        self::assertSame('EK-RUN-002', $builder->attributes['ek.error.code']);
        self::assertSame('FATAL', $builder->attributes['ek.error.severity']);
        self::assertSame('Fatal', $builder->attributes['ek.error.otel_severity']);
        self::assertSame('4', $builder->attributes['ek.flow.id']);
        self::assertSame('1234567890abcdef1234567890abcdef', $builder->attributes['ek.trace.id']);
        self::assertSame('1234567890abcdef', $builder->attributes['ek.span.id']);
        self::assertArrayNotHasKey('ek.context.detail.value',$builder->attributes);
        self::assertArrayNotHasKey('ek.context.detail.ignored',$builder->attributes);

        $event = $span->events[0] ?? [];
        self::assertSame('execkernel.error', $event['name']);
        self::assertSame('ExecKernel error', $event['attributes']['message']);
        self::assertSame('EK-RUN-002', $event['attributes']['error_code']);
    }
}

final class InMemoryLoggerAdapter implements LoggerAdapterInterface
{
    /**
     * @var array<string, mixed>
     */
    private array $last = [];

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $this->last = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function last(): array
    {
        return $this->last;
    }
}

final class InMemoryEventBridge implements EventBridgeInterface
{
    public ?ExecKernelEvent $last = null;

    public function publish(ExecKernelEvent $event): void
    {
        $this->last = $event;
    }

    public function last(): ?ExecKernelEvent
    {
        return $this->last;
    }
}

final class RecordingWebhookTransport
{
    /** @var array<string, string> */
    public array $headers = [];
    public string $endpoint = '';
    public string $payload = '';

    /**
     * @param array<string, string> $headers
     */
    public function __invoke(string $endpoint, array $headers, string $payload): void
    {
        $this->endpoint = $endpoint;
        $this->headers = $headers;
        $this->payload = $payload;
    }
}

final class InMemoryTracer implements TracerInterface
{
    public ?InMemorySpanBuilder $builder = null;

    public function spanBuilder(string $spanName): SpanBuilderInterface
    {
        $this->builder = new InMemorySpanBuilder($spanName);

        return $this->builder;
    }

    public function isEnabled(): bool
    {
        return true;
    }
}

final class InMemorySpanBuilder implements SpanBuilderInterface
{
    public array $attributes = [];
    public ?InMemorySpan $span = null;

    public function __construct(private readonly string $name)
    {
    }

    public function setParent(ContextInterface|false|null $context): SpanBuilderInterface
    {
        return $this;
    }

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanBuilderInterface
    {
        return $this;
    }

    public function setAttribute(string $key, mixed $value): SpanBuilderInterface
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function setAttributes(iterable $attributes): SpanBuilderInterface
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    public function setStartTimestamp(int $timestampNanos): SpanBuilderInterface
    {
        return $this;
    }

    public function setSpanKind(int $spanKind): SpanBuilderInterface
    {
        return $this;
    }

    public function startSpan(): SpanInterface
    {
        $this->span = new InMemorySpan($this->attributes, $this->name);

        return $this->span;
    }
}

final class InMemorySpan implements SpanInterface
{
    public static ?SpanInterface $current = null;

    /** @var array<string, mixed> */
    public array $attributes = [];

    /** @var list<array{name: string, attributes: array<string, mixed>}> */
    public array $events = [];

    public function __construct(array $attributes = [], private readonly string $name = 'span')
    {
        $this->attributes = $attributes;
        self::$current = $this;
    }

    public static function fromContext(ContextInterface $context): SpanInterface
    {
        return self::$current ?? new self();
    }

    public static function getCurrent(): SpanInterface
    {
        return self::$current ?? new self();
    }

    public static function getInvalid(): SpanInterface
    {
        return new self();
    }

    public static function wrap(SpanContextInterface $spanContext): SpanInterface
    {
        return new self();
    }

    public function getContext(): SpanContextInterface
    {
        return new InMemorySpanContext('trace', 'span');
    }

    public function isRecording(): bool
    {
        return true;
    }

    public function setAttribute(string $key, bool|int|float|string|array|null $value): SpanInterface
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function setAttributes(iterable $attributes): SpanInterface
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanInterface
    {
        return $this;
    }

    public function addEvent(string $name, iterable $attributes = [], ?int $timestamp = null): SpanInterface
    {
        $this->events[] = [
            'name' => $name,
            'attributes' => is_array($attributes) ? $attributes : iterator_to_array($attributes),
        ];

        return $this;
    }

    public function recordException(Throwable $exception, iterable $attributes = []): SpanInterface
    {
        return $this;
    }

    public function updateName(string $name): SpanInterface
    {
        return $this;
    }

    public function setStatus(string $code, ?string $description = null): SpanInterface
    {
        $this->attributes['status'] = $code;

        if ($description !== null) {
            $this->attributes['status_description'] = $description;
        }

        return $this;
    }

    public function end(?int $endEpochNanos = null): void
    {
    }

    public function activate(): ScopeInterface
    {
        return new InMemoryScope();
    }

    public function storeInContext(ContextInterface $context): ContextInterface
    {
        return $context;
    }
}

final class InMemorySpanContext implements SpanContextInterface
{
    public function __construct(private readonly string $traceId, private readonly string $spanId)
    {
    }

    public static function createFromRemoteParent(string $traceId, string $spanId, int $traceFlags = 0, ?\OpenTelemetry\API\Trace\TraceStateInterface $traceState = null): SpanContextInterface
    {
        return new self($traceId, $spanId);
    }

    public static function getInvalid(): SpanContextInterface
    {
        return new self('invalid', 'invalid');
    }

    public static function create(string $traceId, string $spanId, int $traceFlags = 0, ?\OpenTelemetry\API\Trace\TraceStateInterface $traceState = null): SpanContextInterface
    {
        return new self($traceId, $spanId);
    }

    public function getTraceId(): string
    {
        return $this->traceId;
    }

    public function getTraceIdBinary(): string
    {
        return $this->traceId;
    }

    public function getSpanId(): string
    {
        return $this->spanId;
    }

    public function getSpanIdBinary(): string
    {
        return $this->spanId;
    }

    public function getTraceFlags(): int
    {
        return 0;
    }

    public function getTraceState(): ?\OpenTelemetry\API\Trace\TraceStateInterface
    {
        return null;
    }

    public function isValid(): bool
    {
        return true;
    }

    public function isRemote(): bool
    {
        return false;
    }

    public function isSampled(): bool
    {
        return false;
    }
}

final class InMemoryScope implements ScopeInterface
{
    public function detach(): int
    {
        return 0;
    }
}

final class InMemoryContext implements ContextInterface
{
    public function activate(): ScopeInterface
    {
        return new InMemoryScope();
    }

    public static function createKey(string $key): ContextKeyInterface
    {
        return new InMemoryContextKey($key);
    }

    public static function getCurrent(): ContextInterface
    {
        return new self();
    }

    public function with(ContextKeyInterface $key, $value): ContextInterface
    {
        return $this;
    }

    public function withContextValue(ImplicitContextKeyedInterface $value): ContextInterface
    {
        return $this;
    }

    public function get(ContextKeyInterface $key)
    {
        return null;
    }
}

final class InMemoryContextKey implements ContextKeyInterface
{
    public function __construct(private readonly string $key)
    {
    }

    public function key(): string
    {
        return $this->key;
    }
}
