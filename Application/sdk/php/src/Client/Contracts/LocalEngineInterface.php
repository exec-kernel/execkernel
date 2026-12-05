<?php

declare(strict_types=1);

namespace ExecKernel\Client\Contracts;

interface LocalEngineInterface
{
    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function start(string $flowId, array $context = [], ?string $lang = null): array;

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function next(array $state, int $edgeId, array $context = []): array;

    /**
     * @return array<string, mixed>
     */
    public function restore(string $sessionId, ?string $lang = null): array;

    /**
     * @return array<string, mixed>
     */
    public function destroy(string $sessionId): array;

    /**
     * @return array<string, mixed>
     */
    public function inspect(string $flowId): array;

    /**
     * @return array<string, mixed>
     */
    public function status(string $sessionId): array;
}
