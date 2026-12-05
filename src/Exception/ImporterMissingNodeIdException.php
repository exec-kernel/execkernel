<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ImporterMissingNodeIdException extends ImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-IMPORT-001',
            message: 'Nodo sin ID válido en el schema.',
            context: $context,
        );
    }
}
