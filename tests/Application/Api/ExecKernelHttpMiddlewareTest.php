<?php

declare(strict_types=1);

namespace ExecKernel\Tests\Application\Api;

use ExecKernel\Application\Api\Middleware\ExecKernelHttpMiddleware;
use ExecKernel\Application\Api\Middleware\HttpRequest;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\EdgeReuseException;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Observability\ArrayExecKernelLogger;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/Fixtures/Benchmarks/GraphFixtures.php';

final class ExecKernelHttpMiddlewareTest extends TestCase
{
    private ExecKernelHttpMiddleware $middleware;
    private InMemorySessionStore $store;

    protected function setUp(): void
    {
        $engine = (new ExecKernelFactory())->build();
        $this->store = new InMemorySessionStore();
        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                return GraphFixtures::smallGraph();
            }
        };

        $this->middleware = new ExecKernelHttpMiddleware(
            $engine,
            $loader,
            $this->store,
        );
    }

    public function testStartCreatesSessionAndTrace(): void
    {
        $response = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
            'context' => ['channel' => 'web'],
        ]));

        self::assertSame(200, $response->getStatus());
        self::assertArrayHasKey('session_id', $response->getBody());
        self::assertArrayHasKey('payload', $response->getBody());
        self::assertArrayHasKey('trace_id', $response->getBody());
        self::assertArrayHasKey('state', $response->getBody());
        self::assertSame(1, $response->getBody()['state']['current_node']);
        self::assertSame(101, $response->getBody()['state']['flow_id']);

        $sessionId = $response->getBody()['session_id'];
        $state = $this->store->load($sessionId);
        self::assertInstanceOf(SessionState::class, $state);
        self::assertSame(101, $state->flowId);
    }

    public function testStartRejectsIncompatibleSdkApiVersions(): void
    {
        $response = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
            'sdk_version' => '1.0.0',
            'api_version' => 'v2',
        ]));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-VERSION-100', $response->getBody()['error']['ek_code']);
        self::assertSame('v2', $response->getBody()['error']['context']['api_version']);
        self::assertSame('1.0.0', $response->getBody()['error']['context']['sdk_version']);
        self::assertSame(['v1'], $response->getBody()['error']['context']['supported_api_versions']);
    }

    public function testStartAllowsCompatibleSdkApiVersions(): void
    {
        $response = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
            'sdk_version' => '1.0.0',
            'api_version' => 'v1',
        ]));

        self::assertSame(200, $response->getStatus());
        self::assertArrayHasKey('session_id', $response->getBody());
    }

    public function testNextPersistsNewState(): void
    {
        $start = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
        ]));
        $sessionId = $start->getBody()['session_id'];

        $next = $this->middleware->next(new HttpRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 1,
        ]));

        self::assertSame(200, $next->getStatus());
        self::assertArrayHasKey('state', $next->getBody());
        self::assertSame(2, $next->getBody()['state']['current_node']);
        $state = $this->store->load($sessionId);
        self::assertInstanceOf(SessionState::class, $state);
        self::assertSame(2, $state->currentNodeId);
    }

    public function testInvalidContextMapsToInputError(): void
    {
        $response = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
            'context' => 'not-an-array',
        ]));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-INPUT-400', $response->getBody()['error']['ek_code']);
        self::assertSame(400, $response->getBody()['error']['http']);
        self::assertSame($response->getBody()['trace_id'], $response->getBody()['error']['trace_id']);
    }

    public function testMissingParameterMapsToInputError(): void
    {
        $response = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'context' => ['channel' => 'web'],
        ]));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-INPUT-400', $response->getBody()['error']['ek_code']);
        self::assertSame(400, $response->getBody()['error']['http']);
        self::assertSame($response->getBody()['trace_id'], $response->getBody()['error']['trace_id']);
    }

    public function testErrorMappingForCycleCode(): void
    {
        $engine = (new ExecKernelFactory())->build();
        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                throw new EdgeReuseException(99);
            }
        };

        $middleware = new ExecKernelHttpMiddleware($engine, $loader, new InMemorySessionStore());
        $response = $middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 1,
        ]));

        self::assertSame(409, $response->getStatus());
        self::assertSame('EK-CYCLE-001', $response->getBody()['error']['ek_code']);
        self::assertSame(409, $response->getBody()['error']['http']);
    }

    public function testErrorMappingForMissingFlowCode(): void
    {
        $engine = (new ExecKernelFactory())->build();
        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                throw new class('EK-FLOW-404', 'Flow no encontrado') extends ExecKernelException {
                };
            }
        };

        $middleware = new ExecKernelHttpMiddleware($engine, $loader, new InMemorySessionStore());
        $response = $middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 1,
        ]));

        self::assertSame(404, $response->getStatus());
        self::assertSame('EK-FLOW-404', $response->getBody()['error']['ek_code']);
        self::assertSame(404, $response->getBody()['error']['http']);
    }

    public function testResumeUsesStoredSession(): void
    {
        $start = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
        ]));

        $resume = $this->middleware->resume(new HttpRequest('POST', '/execkernel/session/resume', [
            'session_id' => $start->getBody()['session_id'],
            'lang' => 'es',
        ]));

        self::assertSame(200, $resume->getStatus());
        self::assertArrayHasKey('state', $resume->getBody());
        self::assertArrayHasKey('payload', $resume->getBody());
    }

    public function testDestroyDeletesSession(): void
    {
        $start = $this->middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
        ]));
        $sessionId = $start->getBody()['session_id'];

        $response = $this->middleware->destroy(new HttpRequest('DELETE', '/execkernel/session/' . $sessionId));

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getBody()['deleted']);
        self::assertNull($this->store->load($sessionId));
    }

    public function testLogsIncludeRequestCorrelationAndEndpoint(): void
    {
        $logger = new ArrayExecKernelLogger();
        $engine = (new ExecKernelFactory())->build();
        $store = new InMemorySessionStore();
        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                return GraphFixtures::smallGraph();
            }
        };

        $middleware = new ExecKernelHttpMiddleware($engine, $loader, $store, logger: $logger);

        $response = $middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'flow' => 101,
        ]));

        $entries = $logger->entries();
        self::assertCount(1, $entries);
        $context = $entries[0]['context'];
        self::assertSame('/execkernel/session/start', $context['endpoint']);
        self::assertSame($response->getBody()['trace_id'], $context['correlation_id']);
        self::assertArrayHasKey('ek_code', $context);
    }

    public function testErrorLogsIncludeEkCode(): void
    {
        $logger = new ArrayExecKernelLogger();
        $engine = (new ExecKernelFactory())->build();
        $store = new InMemorySessionStore();
        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                return GraphFixtures::smallGraph();
            }
        };

        $middleware = new ExecKernelHttpMiddleware($engine, $loader, $store, logger: $logger);

        $response = $middleware->start(new HttpRequest('POST', '/execkernel/session/start', [
            'context' => ['channel' => 'web'],
        ]));

        $entries = $logger->entries();
        self::assertCount(1, $entries);
        $context = $entries[0]['context'];
        self::assertSame('EK-INPUT-400', $context['ek_code']);
        self::assertSame('/execkernel/session/start', $context['endpoint']);
        self::assertSame($response->getBody()['trace_id'], $context['correlation_id']);
    }
}

final class InMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions = [];

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $this->sessions[$sessionId] = $state;

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }
}
