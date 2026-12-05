<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class NodeNotFoundException extends InvalidNodeSelectionException
{
    public function __construct(int $nodeId)
    {
        parent::__construct($nodeId);
    }
}
