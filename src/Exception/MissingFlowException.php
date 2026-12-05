<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingFlowException extends FlowNotFoundException
{
    public function __construct(string $flowId)
    {
        parent::__construct($flowId);
    }
}
