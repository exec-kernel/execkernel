<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ImporterBrokenEdgeReferenceException extends ImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-IMPORT-002',
            message: 'Edge points to a nonexistent node in the schema.',
            context: $context,
        );
    }
}
