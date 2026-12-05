<?php
declare(strict_types=1);

namespace ExecKernel\DTO;

use ExecKernel\Utils\SdkData;

final class NodePayloadDTO
{
    public readonly array $edges;
    public readonly ?array $extras;

    public function __construct(
        public readonly int $nodeId,
        public readonly ?string $title,
        public readonly ?string $subtitle,
        public readonly ?string $description,
        array $edges,
        ?array $extras=null,
    ) {
        $this->edges=SdkData::edges($edges);
        $this->extras=$extras===null?null:SdkData::snapshot($extras,'payload.extras');
    }
}
