<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InfiniteLoopRiskException extends GraphException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-CYCLE-003',
            message: 'Patrón detectado que puede causar bucles.',
            context: $context,
        );
    }
}
