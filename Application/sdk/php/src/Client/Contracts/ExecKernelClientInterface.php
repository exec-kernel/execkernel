<?php

declare(strict_types=1);

namespace ExecKernel\Client\Contracts;

use ExecKernel\DTO\GraphInspectionDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\SessionStatusDTO;

interface ExecKernelClientInterface
{
    public function start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO;

    public function navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO;

    public function resume(string $sessionId, ?string $lang = null): SessionStateDTO;

    public function destroy(string $sessionId): bool;

    public function inspect(string $flowId): GraphInspectionDTO;

    public function status(string $sessionId): SessionStatusDTO;
}
