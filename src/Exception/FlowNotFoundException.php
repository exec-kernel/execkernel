<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class FlowNotFoundException extends ApiException
{
    public function __construct(string $flowId)
    {
        parent::__construct(
            ekCode: 'EK-API-004',
            message: 'Flow no encontrado.',
            context: ['flow_id' => $flowId],
            httpStatus: 404,
        );
    }
}
