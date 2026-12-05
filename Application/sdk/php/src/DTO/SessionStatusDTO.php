<?php

declare(strict_types=1);

namespace ExecKernel\DTO;

use ExecKernel\Utils\SdkData;

final class SessionStatusDTO
{
    public readonly ?array $logsTail;

    /**
     * @param array<int, mixed>|null $logsTail
     */
    public function __construct(
        public readonly int $currentNode,
        public readonly ?string $nodeStatus = null,
        ?array $logsTail = null,
    ) {
        $this->logsTail=$logsTail===null?null:SdkData::snapshot($logsTail,'logs_tail');
    }
}
