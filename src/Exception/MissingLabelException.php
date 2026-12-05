<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingLabelException extends LabelException
{
    public function __construct(int $edgeId, string $lang)
    {
        parent::__construct(
            ekCode: 'EK-META-004',
            message: 'Label requerido no disponible.',
            context: ['edge_id' => $edgeId, 'lang' => $lang],
        );
    }
}
