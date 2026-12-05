<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SqlLoaderQueryException extends LoaderException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-LOADER-002',
            message: 'Error en la consulta SQL del loader.',
            context: $context,
        );
    }
}
