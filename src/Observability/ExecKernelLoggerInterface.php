<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface ExecKernelLoggerInterface extends LoggerAdapterInterface
{
    /**
     * Logging context must always include the normalized metadata used across the engine.
     *
     * @param array{
     *     ek_code?: string|null,
     *     timestamp?: string|null,
     *     flow_id?: int|null,
     *     session_id?: string|null,
     *     node_id?: int|null,
     *     edge_id?: int|null,
     *     message?: string|null,
     *     event?: string|null,
     *     reason?: string|null,
     *     rule_type?: string|null,
     *     rule_params?: array<string, mixed>|null,
     *     exception_class?: string|null,
     *     outputs_count?: int|null,
     *     visited_edges?: array<int, int>|null,
     * } $context
     */
    public function log(string $level, string $message, array $context = []): void;
}
