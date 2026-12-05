<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Exception\ImporterMalformedSchemaException;

final class EdgeFactory
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $labels
     * @param array<int, mixed> $conditions
     */
    public function create(array $data, array $labels, array $conditions): Edge
    {
        $id = $data['id'] ?? null;
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        if (!is_int($id) || !is_int($from) || !is_int($to)) {
            throw new ImporterMalformedSchemaException([
                'edge' => $data,
            ]);
        }

        return new Edge(
            id: $id,
            fromNode: $from,
            toNode: $to,
        );
    }
}
