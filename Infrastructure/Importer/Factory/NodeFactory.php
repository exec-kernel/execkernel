<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Graph\Node;
use ExecKernel\Exception\ImporterMissingNodeIdException;
use ExecKernel\Exception\ImporterMalformedSchemaException;

final class NodeFactory
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): Node
    {
        $id = $data['id'] ?? null;
        if (!is_int($id)) {
            throw new ImporterMissingNodeIdException([
                'node' => $data,
            ]);
        }

        $isTerminal = $data['is_terminal'] ?? $data['isTerminal'] ?? false;
        if (!is_bool($isTerminal) && !is_int($isTerminal)) {
            throw new ImporterMalformedSchemaException([
                'node' => $data,
            ]);
        }

        return new Node(
            id: $id,
            isTerminal: (bool) $isTerminal,
        );
    }
}
