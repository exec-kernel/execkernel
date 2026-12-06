<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MaxDepthExceededException extends SecurityException
{
    public function __construct(int $maxDepth, int $currentDepth)
    {
        parent::__construct(
            ekCode: 'EK-SEC-POL-002',
            message: 'Maximum allowed depth exceeded.',
            context: [
                'max_depth' => $maxDepth,
                'current_depth' => $currentDepth,
            ],
        );
    }
}
