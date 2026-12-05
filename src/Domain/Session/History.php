<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Exception\HistoryLimitExceededException;
use ExecKernel\Exception\InvalidSessionStateException;

final class History
{
    /** @var int[] */
    private array $edges;

    /** @var int[] */
    private array $nodes;

    private HistoryOverflowPolicy $overflowPolicy;

    /**
     * @param int[] $edges
     * @param int[] $nodes
     */
    public function __construct(
        array $edges = [],
        array $nodes = [],
        ?HistoryOverflowPolicy $overflowPolicy = null,
    )
    {
        $this->overflowPolicy = self::effectivePolicy($overflowPolicy ?? HistoryOverflowPolicy::PRESERVE);
        $this->edges = self::enforceBudget(self::validatedItems($edges, 'edges'), 'edges', $this->overflowPolicy);
        $this->nodes = self::enforceBudget(self::validatedItems($nodes, 'nodes'), 'nodes', $this->overflowPolicy);
    }

    public function hasEdge(int $edgeId): bool
    {
        return in_array($edgeId, $this->edges, true);
    }

    public function hasNode(int $nodeId): bool
    {
        return in_array($nodeId, $this->nodes, true);
    }

    public function withEdge(int $edgeId): self
    {
        $next=clone $this;
        $next->overflowPolicy=self::effectivePolicy($this->overflowPolicy);
        $next->edges=self::enforceBudget([...$this->edges,$edgeId],'edges',$next->overflowPolicy);
        return $next;
    }

    public function withNode(int $nodeId): self
    {
        $next=clone $this;
        $next->overflowPolicy=self::effectivePolicy($this->overflowPolicy);
        $next->nodes=self::enforceBudget([...$this->nodes,$nodeId],'nodes',$next->overflowPolicy);
        return $next;
    }

    public function withOverflowPolicy(HistoryOverflowPolicy $policy): self
    {
        $policy = self::effectivePolicy($policy);
        if ($policy === $this->overflowPolicy) {
            return $this;
        }

        return new self($this->edges, $this->nodes, $policy);
    }

    public function overflowPolicy(): HistoryOverflowPolicy
    {
        return $this->overflowPolicy;
    }

    /**
     * @return int[]
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * @return int[]
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return array{edges: int[], nodes: int[], overflow_policy: string}
     */
    public function toArray(): array
    {
        return [
            'edges' => $this->edges,
            'nodes' => $this->nodes,
            'overflow_policy' => $this->overflowPolicy->value,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $edges = $data['edges'] ?? [];
        $nodes = $data['nodes'] ?? [];
        $policy = $data['overflow_policy'] ?? null;

        if (!is_array($edges) || !is_array($nodes)) {
            throw new InvalidSessionStateException([
                'reason' => 'history_invalid_format',
                'history' => $data,
            ]);
        }

        $overflowPolicy = HistoryOverflowPolicy::REJECT;
        if ($policy !== null) {
            if (!is_string($policy)) {
                throw new InvalidSessionStateException([
                    'reason' => 'history_overflow_policy_invalid',
                    'overflow_policy' => $policy,
                ]);
            }

            $overflowPolicy = HistoryOverflowPolicy::tryFrom($policy);
            if (!$overflowPolicy instanceof HistoryOverflowPolicy) {
                throw new InvalidSessionStateException([
                    'reason' => 'history_overflow_policy_invalid',
                    'overflow_policy' => $policy,
                ]);
            }
        }

        // Old snapshots written in truncate mode at the historical boundary
        // may already have lost data. Never resume them as if complete.
        if ($overflowPolicy === HistoryOverflowPolicy::TRUNCATE
            && (count($edges) >= PerformanceBudget::HISTORY_MAX_LENGTH
                || count($nodes) >= PerformanceBudget::HISTORY_MAX_LENGTH)) {
            throw new InvalidSessionStateException([
                'reason' => 'history_legacy_truncation_possible',
                'edges_count' => count($edges),
                'nodes_count' => count($nodes),
                'legacy_limit' => PerformanceBudget::HISTORY_MAX_LENGTH,
            ]);
        }

        $history = new self($edges, $nodes, $overflowPolicy);
        if ($overflowPolicy === HistoryOverflowPolicy::TRUNCATE) {
            // Keep the exact legacy wire marker for non-saturated snapshots
            // so integrity signatures and existing hashes remain verifiable.
            // Any subsequent append or explicit policy change writes preserve.
            $history->overflowPolicy = HistoryOverflowPolicy::TRUNCATE;
        }

        return $history;
    }

    private static function effectivePolicy(HistoryOverflowPolicy $policy): HistoryOverflowPolicy
    {
        return $policy === HistoryOverflowPolicy::TRUNCATE
            ? HistoryOverflowPolicy::PRESERVE
            : $policy;
    }

    /** @return int[] */
    private static function validatedItems(array $items, string $type): array
    {
        $validated = [];
        foreach ($items as $key => $item) {
            if (!is_int($item)) {
                throw new InvalidSessionStateException([
                    'reason' => 'history_' . $type . '_invalid_format',
                    $type => $items,
                ]);
            }
            // Assignment by value removes references held by the caller.
            $validated[$key] = $item;
        }
        return $validated;
    }

    /**
     * @param int[] $items
     * @return int[]
     */
    private static function enforceBudget(
        array $items,
        string $type,
        HistoryOverflowPolicy $policy,
    ): array
    {
        $count = count($items);

        if ($policy->isReject() && $count > PerformanceBudget::HISTORY_MAX_LENGTH) {
            throw new HistoryLimitExceededException($type, $count, PerformanceBudget::HISTORY_MAX_LENGTH);
        }

        return $items;
    }
}
