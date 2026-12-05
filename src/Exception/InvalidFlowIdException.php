<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidFlowIdException extends MalformedRequestException
{
    public function __construct(string $flowId)
    {
        parent::__construct(
            message: 'Flow id inválido.',
            context: ['flow_id' => $flowId],
        );
    }
}
