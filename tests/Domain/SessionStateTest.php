<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ContextLimitExceededException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class SessionStateTest extends TestCase
{
    public function testSessionStateIsImmutable(): void
    {
        $timestamp = 1700000000;
        $context = new Context(['age' => 18]);
        $history = new History([10], [1]);
        $state = new SessionState('1', 1, $context, $history, $timestamp, $timestamp, $timestamp, flowId: 1);

        $newContext = $context->with('age', 19);
        $newHistory = $history->withEdge(11);
        $newState = $state->withNode(2)->withContext($newContext)->withHistory($newHistory);

        self::assertSame(1, $state->currentNodeId);
        self::assertSame(18, $state->context->get('age'));
        self::assertSame([10], $state->history->edges());

        self::assertSame(2, $newState->currentNodeId);
        self::assertSame(19, $newState->context->get('age'));
        self::assertSame([10, 11], $newState->history->edges());
    }

    public function testContextAndHistoryReturnNewInstances(): void
    {
        $timestamp = 1700000000;
        $context = new Context();
        $history = new History();

        $updatedContext = $context->with('flag', true);
        $updatedHistory = $history->withNode(1)->withEdge(10);

        $state = new SessionState('1', 1, $context, $history, $timestamp, $timestamp, $timestamp, flowId: 1);
        $updatedState = $state->withContext($updatedContext, $timestamp + 10)
            ->withHistory($updatedHistory, $timestamp + 10, $timestamp + 10);

        self::assertNotSame($context, $updatedContext);
        self::assertNotSame($history, $updatedHistory);
        self::assertSame([], $history->nodes());
        self::assertSame([], $history->edges());
        self::assertSame(['flag' => true], $updatedContext->all());
        self::assertSame([1], $updatedHistory->nodes());
        self::assertSame([10], $updatedHistory->edges());
        self::assertSame($timestamp + 10, $updatedState->updatedAt);
        self::assertSame($timestamp + 10, $updatedState->lastTransitionAt);
    }

    public function testTimestampSerializationIsConsistent(): void
    {
        $timestamp = 1700000000;
        $state = new SessionState('1', 1, new Context(), new History(), $timestamp, $timestamp + 10, $timestamp + 10, flowId: 1);

        $payload = $state->toArray();
        $rehydrated = SessionState::fromArray($payload);

        self::assertSame($timestamp, $rehydrated->createdAt);
        self::assertSame($timestamp + 10, $rehydrated->updatedAt);
        self::assertSame($timestamp + 10, $rehydrated->lastTransitionAt);
    }

    public function testVersionSerializationIsConsistent(): void
    {
        $timestamp = 1700000000;
        $state = new SessionState(
            '1',
            1,
            new Context(),
            new History(),
            $timestamp,
            $timestamp,
            $timestamp,
            '1.0.0',
            '2.1',
            flowId: 1,
        );

        $payload = $state->toArray();
        $rehydrated = SessionState::fromArray($payload);

        self::assertSame('1.0.0', $rehydrated->graphVersion);
        self::assertSame('2.1', $rehydrated->dslVersion);
    }

    public function testSessionStateFromArrayRejectsContextOverBudget(): void
    {
        $context = [];

        for ($i = 0; $i <= PerformanceBudget::CONTEXT_MAX_ENTRIES; $i++) {
            $context['key_' . $i] = $i;
        }

        $this->expectException(ContextLimitExceededException::class);

        SessionState::fromArray([
            'graph_code' => '1',
            'flow_id' => 1,
            'current_node' => 1,
            'context' => $context,
            'history' => ['edges' => [], 'nodes' => []],
            'created_at' => 1,
            'updated_at' => 1,
            'last_transition_at' => 1,
        ]);
    }
}
