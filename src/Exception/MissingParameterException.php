<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingParameterException extends ApiException
{
    public function __construct(string $parameter)
    {
        parent::__construct(
            ekCode: 'EK-API-002',
            message: 'Missing required parameter.',
            context: ['parameter' => $parameter],
        );
    }
}
