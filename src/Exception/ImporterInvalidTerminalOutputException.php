<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ImporterInvalidTerminalOutputException extends ImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-IMPORT-004',
            message: 'Invalid terminal output in the schema.',
            context: $context,
        );
    }
}
