<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\HistoryOverflowPolicy;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Exception\HistoryLimitExceededException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\Context;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class HistoryTest extends TestCase
{
    public function testHistoryTracksEdgesAndNodes(): void
    {
        $history = new History([10], [1]);

        self::assertTrue($history->hasEdge(10));
        self::assertFalse($history->hasEdge(11));
        self::assertTrue($history->hasNode(1));
        self::assertFalse($history->hasNode(2));
    }

    public function testHistoryWithMethodsAreImmutable(): void
    {
        $history = new History();
        $updated = $history->withEdge(10)->withNode(1);

        self::assertSame([], $history->edges());
        self::assertSame([], $history->nodes());
        self::assertSame([10], $updated->edges());
        self::assertSame([1], $updated->nodes());
        self::assertNotSame($history, $updated);
    }

    public function testDefaultHistoryPreservesBothListsBeyondFormerBudget(): void
    {
        $limit = PerformanceBudget::HISTORY_MAX_LENGTH;
        $history = new History(range(1, $limit), range(1, $limit));
        $updated = $history->withEdge($limit + 1)->withNode(1);

        self::assertSame(HistoryOverflowPolicy::PRESERVE, $updated->overflowPolicy());
        self::assertSame(range(1, $limit + 1), $updated->edges());
        self::assertSame([...range(1, $limit), 1], $updated->nodes());
        self::assertTrue($updated->hasEdge(1));
        self::assertTrue($updated->hasNode(1));
        self::assertSame(range(1, $limit), $history->edges());
        self::assertSame(range(1, $limit), $history->nodes());
        self::assertSame($updated->toArray(), History::fromArray($updated->toArray())->toArray());
    }

    public function testLegacyUnmarkedSnapshotKeepsRejectFallback(): void
    {
        $this->expectException(HistoryLimitExceededException::class);
        History::fromArray(['edges' => range(1, PerformanceBudget::HISTORY_MAX_LENGTH + 1), 'nodes' => []]);
    }

    public function testExplicitRejectPolicyBlocksOverflowWithoutMutation(): void
    {
        $limit = PerformanceBudget::HISTORY_MAX_LENGTH;
        $history = new History(range(1, $limit), range(1, $limit), HistoryOverflowPolicy::REJECT);
        $before = $history->toArray();
        foreach (['withEdge', 'withNode'] as $method) {
            try {
                $history->$method($limit + 1);
                self::fail('Expected explicit budget rejection.');
            } catch (HistoryLimitExceededException $exception) {
                self::assertSame('EK-PERF-004', $exception->ekCode);
                self::assertSame($before, $history->toArray());
            }
        }
    }

    public function testLegacyConstructorAndPolicySelectionNeverTruncate(): void
    {
        $values = range(1, PerformanceBudget::HISTORY_MAX_LENGTH + 2);
        $history = new History($values, $values, HistoryOverflowPolicy::TRUNCATE);
        self::assertSame($values, $history->edges());
        self::assertSame($values, $history->nodes());
        self::assertSame(HistoryOverflowPolicy::PRESERVE, $history->overflowPolicy());
        self::assertSame($history->toArray(), $history->withOverflowPolicy(HistoryOverflowPolicy::TRUNCATE)->toArray());
    }

    public function testLegacySaturatedSnapshotsFailClosed(): void
    {
        $limit = PerformanceBudget::HISTORY_MAX_LENGTH;
        foreach ([
            ['edges' => range(1, $limit), 'nodes' => []],
            ['edges' => [], 'nodes' => range(1, $limit)],
            ['edges' => range(1, $limit + 1), 'nodes' => []],
        ] as $data) {
            try {
                History::fromArray($data + ['overflow_policy' => 'truncate']);
                self::fail('Expected possibly truncated history rejection.');
            } catch (InvalidSessionStateException $exception) {
                self::assertSame('EK-SESSION-002', $exception->ekCode);
                self::assertSame('history_legacy_truncation_possible', $exception->context['reason']);
            }
        }
    }

    public function testShortLegacySnapshotPreservesSignedRepresentationThenUpgradesOnAppend(): void
    {
        $legacy = ['edges' => [10], 'nodes' => [1, 2], 'overflow_policy' => 'truncate'];
        $history = History::fromArray($legacy);
        self::assertSame($legacy, $history->toArray());
        $state = new SessionState('1', 2, new Context(), $history, 100, 100, 100, flowId: 1);
        $integrity = new HmacSessionIntegritySigner('test-only');
        $signature = $integrity->sign($state);
        $loaded = SessionState::fromArray($state->toArray(), integrity: $integrity, signature: $signature);
        self::assertSame($state->toArray(), $loaded->toArray());

        $next = $loaded->history->withEdge(11)->withNode(1);
        self::assertSame([10, 11], $next->edges());
        self::assertSame([1, 2, 1], $next->nodes());
        self::assertSame('preserve', $next->toArray()['overflow_policy']);
        self::assertSame($legacy, $loaded->history->toArray());
    }
}
