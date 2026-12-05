<?php

declare(strict_types=1);

use ExecKernel\Application\Api\Controllers\ExecKernelController;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Runtime/bootstrap.php';
require_once __DIR__ . '/../../../Application/api/DTO/ExecKernelRequest.php';
require_once __DIR__ . '/../../../Application/api/Controllers/ExecKernelController.php';

final class ExecKernelControllerSessionPersistenceTest extends TestCase
{
    public function testPersistFalseDoesNotTouchStore(): void
    {
        $store = new SpySessionStore();
        $engine = (new ExecKernelFactory())->build();
        $controller = new ExecKernelController($engine, $this->projectRoot(), $store);

        $response = $controller->handleNext([
            'session' => 'sess-no-persist',
            'edge' => 1,
            'scenario' => 'S1',
            'lang' => 'es',
            'timestamp' => 123,
            'persist' => false,
        ]);

        self::assertSame(200, $response['status']);
        self::assertSame(0, $store->loadCalls);
        self::assertSame(0, $store->saveCalls);
    }

    public function testPersistTrueLoadsAndSavesState(): void
    {
        $existingState = new SessionState('graph-101', 2, new Context(), new History([1], [1, 2]), 0, 0, 0, flowId: 101);
        $store = new SpySessionStore([
            'sess-persist' => $existingState,
        ]);
        $engine = (new ExecKernelFactory())->build();
        $controller = new ExecKernelController($engine, $this->projectRoot(), $store);

        $response = $controller->handleNext([
            'session' => 'sess-persist',
            'edge' => 2,
            'scenario' => 'S1',
            'lang' => 'es',
            'timestamp' => 456,
            'persist' => true,
        ]);

        self::assertSame(200, $response['status']);
        self::assertSame(1, $store->loadCalls);
        self::assertSame(1, $store->saveCalls);
        self::assertNotNull($store->lastSavedState);
        self::assertSame(3, $store->lastSavedState->currentNodeId);
        self::assertSame(3, $response['body']['session']['current_node']);
    }

    private function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}

final class SpySessionStore implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions;
    public int $loadCalls = 0;
    public int $saveCalls = 0;
    public int $deleteCalls = 0;
    public ?SessionState $lastSavedState = null;

    /**
     * @param array<string, SessionState> $sessions
     */
    public function __construct(array $sessions = [])
    {
        $this->sessions = $sessions;
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $this->saveCalls++;
        $this->lastSavedState = $state;
        $this->sessions[$sessionId] = $state;

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        $this->loadCalls++;

        return $this->sessions[$sessionId] ?? null;
    }

    public function delete(string $sessionId): void
    {
        $this->deleteCalls++;
        unset($this->sessions[$sessionId]);
    }
}
