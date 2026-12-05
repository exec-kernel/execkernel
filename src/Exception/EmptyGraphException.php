<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EmptyGraphException extends GraphException
{
    public function __construct()
    {
        parent::__construct(
            ekCode: 'EK-VALID-001',
            message: 'El grafo no contiene nodos.',
            context: [],
        );
    }
}
