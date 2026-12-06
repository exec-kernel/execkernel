<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateLabelException extends LabelException
{
    public function __construct(int $edgeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-002',
            message: 'Duplicate label for the edge and language.',
            context: ['edge_id' => $edgeId, 'lang' => $lang],
        );
    }
}
