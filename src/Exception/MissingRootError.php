<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingRootError extends MermaidImporterException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-001',
            message: 'No se ha definido nodo raíz en Mermaid.',
            context: $context,
        );
    }
}
