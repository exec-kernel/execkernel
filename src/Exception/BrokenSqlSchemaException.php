<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class BrokenSqlSchemaException extends LoaderException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-LOADER-003',
            message: 'Broken or incompatible SQL schema.',
            context: $context,
        );
    }
}
