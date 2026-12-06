<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Session\History;
use ExecKernel\Exception\CycleBreakerViolationException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class CycleBreakerTest extends TestCase
{
    public function testAllowsUnusedEdge(): void
    {
        $history = new History([10], [1, 2]);
        $breaker = new CycleBreaker(new FlowEventsDispatcher());

        $breaker->assertEdgeAllowed(11, $history);

        self::assertTrue(true);
    }

    public function testBlocksReusedEdge(): void
    {
        $history = new History([10], [1, 2]);
        $breaker = new CycleBreaker(new FlowEventsDispatcher());

        $this->expectException(CycleBreakerViolationException::class);

        $breaker->assertEdgeAllowed(10, $history);
    }

    public function testBlocksReusedEdgeEmitsAliasEvent(): void
    {
        $history = new History([10], [1, 2]);
        $dispatcher = new FlowEventsDispatcher();
        $breaker = new CycleBreaker($dispatcher);

        $dispatcher->startCapture();

        try {
            $breaker->assertEdgeAllowed(10, $history);
            self::fail('Expected CycleBreakerViolationException was not thrown.');
        } catch (CycleBreakerViolationException) {
            $events = $dispatcher->stopCapture();
            $this->assertAliasEventMatches($events, 'navigation.cycle.detected', 'cyclebreaker.block');
        }
    }

    /**
     * @param array<int, array{event: string, payload: array<string, mixed>}> $events
     */
    private function assertAliasEventMatches(array $events, string $sourceEvent, string $aliasEvent): void
    {
        $source = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === $sourceEvent,
        ));
        $alias = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === $aliasEvent,
        ));

        self::assertCount(1, $source);
        self::assertCount(1, $alias);
        self::assertSame($source[0]['payload'], $alias[0]['payload']);
    }
}
