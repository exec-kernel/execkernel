<?php

declare(strict_types=1);

namespace ExecKernel\DTO;

use ExecKernel\Utils\SdkData;

final class GraphInspectionDTO
{
    public readonly array $nodes;
    public readonly array $edges;
    public readonly array $labels;

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, array<string, mixed>> $labels
     */
    public function __construct(
        array $nodes,
        array $edges,
        array $labels,
    ) {
        $this->nodes=SdkData::rows($nodes,'nodes');
        $this->edges=SdkData::rows($edges,'edges');
        $this->labels=SdkData::rows($labels,'labels');
    }
}
