<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MultipleRootsException extends GraphException
{
    public function __construct(int $count)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-002',
            message: 'El grafo contiene múltiples nodos raíz.',
            context: ['root_count' => $count],
        );
    }
}
