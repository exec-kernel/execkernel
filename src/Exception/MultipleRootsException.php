<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MultipleRootsException extends GraphException
{
    public function __construct(int $count)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-002',
            message: 'The graph has multiple root nodes.',
            context: ['root_count' => $count],
        );
    }
}
