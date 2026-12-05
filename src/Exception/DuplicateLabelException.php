<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateLabelException extends LabelException
{
    public function __construct(int $edgeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-002',
            message: 'Label duplicado para el edge e idioma.',
            context: ['edge_id' => $edgeId, 'lang' => $lang],
        );
    }
}
