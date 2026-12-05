<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Exception\ImporterMalformedSchemaException;

final class MetadataFactory
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): Metadata
    {
        $id = $data['id'] ?? null;
        $nodeId = $data['node_id'] ?? null;
        $lang = $data['lang'] ?? null;
        $title = $data['title'] ?? null;

        if (!is_int($id) || !is_int($nodeId) || !is_string($lang) || !is_string($title)) {
            throw new ImporterMalformedSchemaException([
                'metadata' => $data,
            ]);
        }

        $subtitle = $data['subtitle'] ?? null;
        $description = $data['description'] ?? null;

        if ($subtitle !== null && !is_string($subtitle)) {
            $subtitle = null;
        }

        if ($description !== null && !is_string($description)) {
            $description = null;
        }

        $extras = $data['extras'] ?? null;
        if ($extras !== null && !is_array($extras)) {
            $extras = null;
        }

        return new Metadata(
            id: $id,
            nodeId: $nodeId,
            lang: $lang,
            title: $title,
            subtitle: $subtitle,
            description: $description,
            extras: $extras,
        );
    }
}
