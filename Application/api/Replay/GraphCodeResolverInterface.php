<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Replay;

interface GraphCodeResolverInterface
{
    public function resolveGraphCode(int $flowId): string;
}
