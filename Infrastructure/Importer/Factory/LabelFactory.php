<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\Factory;

use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Exception\ImporterMalformedSchemaException;

final class LabelFactory
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): EdgeLabel
    {
        $edgeId = $data['edge_id'] ?? null;
        $lang = $data['lang'] ?? null;
        $text = $data['text'] ?? null;

        if (!is_int($edgeId) || !is_string($lang) || !is_string($text)) {
            throw new ImporterMalformedSchemaException([
                'label' => $data,
            ]);
        }

        $description = $data['description'] ?? null;
        if ($description !== null && !is_string($description)) {
            $description = null;
        }

        $extras = $data['extras'] ?? null;
        if ($extras !== null && !is_array($extras)) {
            $extras = null;
        }

        return new EdgeLabel(
            edgeId: $edgeId,
            lang: $lang,
            text: $text,
            description: $description,
            extras: $extras,
        );
    }
}
