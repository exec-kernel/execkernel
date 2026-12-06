<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidTerminalError extends MermaidImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-IMPORT-004',
            message: 'Invalid or missing Mermaid terminal node.',
            context: $context,
        );
    }
}
