<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingRootException extends GraphException
{
    public function __construct()
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-001',
            message: 'El grafo no contiene un nodo raíz.',
            context: [],
        );
    }
}
