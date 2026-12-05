<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\DuplicateMetadataException;
use ExecKernel\Exception\InvalidMetadataException;
use ExecKernel\Exception\StrictValidationException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class MetadataValidationRule implements GraphValidationRuleInterface
{
    public function __construct(private readonly bool $strict = true)
    {
    }

    public function validate(RawGraphData $data): void
    {
        $allowedLangs = $data->allowedLangs();
        $seen = [];
        $metadataByNode = [];

        foreach ($data->metadata() as $metadata) {
            $nodeId = $metadata['node_id'] ?? null;
            $lang = $metadata['lang'] ?? null;
            $title = $metadata['title'] ?? null;
            if (!is_int($nodeId) || !is_string($lang) || !preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $lang)
                || !is_string($title) || trim($title) === ''
                || (isset($metadata['subtitle']) && !is_string($metadata['subtitle']))
                || (isset($metadata['description']) && !is_string($metadata['description']))
                || (isset($metadata['extras']) && !is_array($metadata['extras']))) {
                throw new InvalidMetadataException('Metadata con formato inválido.', ['metadata' => $metadata]);
            }

            if ($this->strict && $allowedLangs !== [] && !in_array($lang, $allowedLangs, true)) {
                throw new UnknownLanguageException($lang, $allowedLangs);
            }

            $key = $nodeId . '|' . $lang;
            if (array_key_exists($key, $seen)) {
                throw new DuplicateMetadataException($nodeId, $lang);
            }

            $seen[$key] = true;
            $metadataByNode[$nodeId][$lang] = true;
        }

        if (!$this->strict) {
            return;
        }

        $defaultLang = $data->defaultLang();
        if (!is_string($defaultLang) || $defaultLang === '') {
            throw new StrictValidationException('Idioma principal requerido para metadata.', [
                'graph' => $data->graphCode(),
            ]);
        }

        foreach ($data->nodesById() as $nodeId => $node) {
            if (!isset($metadataByNode[$nodeId][$defaultLang])) {
                throw new StrictValidationException('Metadata requerida no disponible en idioma principal.', [
                    'node_id' => $nodeId,
                    'lang' => $defaultLang,
                ]);
            }
        }
    }
}
