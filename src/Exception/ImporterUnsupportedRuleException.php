<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ImporterUnsupportedRuleException extends ImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-IMPORT-003',
            message: 'Tipo de regla no soportado en el schema.',
            context: $context,
        );
    }
}
