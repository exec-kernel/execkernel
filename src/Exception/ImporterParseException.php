<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ImporterParseException extends LoaderException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-LOADER-004',
            message: 'Error parseando importador o DSL.',
            context: $context,
        );
    }
}
