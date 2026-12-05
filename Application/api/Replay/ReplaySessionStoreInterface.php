<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Replay;

interface ReplaySessionStoreInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function loadDebugReplayTrace(string $sessionId): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function loadStateExport(string $sessionId): ?array;

    /**
     * Save the report for this session. The middleware confirms the exact
     * typed report (including its unique report_id) through readback.
     * The consumer owns storage durability, concurrency and retention.
     *
     * @param array<string, mixed> $report
     */
    public function saveComparisonReport(string $sessionId, array $report): void;

    /**
     * @return array<string, mixed>|null
     */
    public function loadComparisonReport(string $sessionId): ?array;
}
