<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingSelectionException extends SessionException
{
    public function __construct()
    {
        parent::__construct(
            ekCode: 'EK-SELECT-003',
            message: 'No se seleccionó un edge.',
            context: [],
        );
    }
}
