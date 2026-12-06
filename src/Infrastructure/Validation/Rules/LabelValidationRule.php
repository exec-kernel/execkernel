<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\DuplicateLabelException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\StrictValidationException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class LabelValidationRule implements GraphValidationRuleInterface
{
    private const LANG_REGEX = '/^[a-z]{2}(-[A-Z]{2})?$/';

    public function __construct(private readonly bool $strict = true)
    {
    }

    public function validate(RawGraphData $data): void
    {
        $allowedLangs = $data->allowedLangs();
        $seen = [];
        $edgesById = $data->edgesById();
        $labelsByEdge = [];

        foreach ($data->labels() as $label) {
            $edgeId = $label['edge_id'] ?? null;
            $lang = $label['lang'] ?? null;
            if (!is_int($edgeId) || !array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException(
                    'Label has no valid edge.',
                    ['label' => $label],
                    'EK-GRAPH-011'
                );
            }

            if (!is_string($lang) || $lang === '') {
                throw new GraphValidationException(
                    'Label has no valid language.',
                    ['label' => $label],
                    'EK-GRAPH-011'
                );
            }

            if (!preg_match(self::LANG_REGEX, $lang)) {
                throw new GraphValidationException(
                    'Label has an invalid language.',
                    ['label' => $label],
                    'EK-GRAPH-011'
                );
            }

            $text = $label['text'] ?? null;
            if (!is_string($text) || trim($text) === ''
                || (isset($label['description']) && !is_string($label['description']))
                || (isset($label['extras']) && !is_array($label['extras']))) {
                throw new GraphValidationException('Invalid label format.', ['edge_id' => $edgeId, 'lang' => $lang], 'EK-GRAPH-011');
            }

            if ($this->strict && $allowedLangs !== [] && !in_array($lang, $allowedLangs, true)) {
                throw new UnknownLanguageException($lang, $allowedLangs);
            }

            $key = $edgeId . '|' . $lang;
            if (array_key_exists($key, $seen)) {
                throw new DuplicateLabelException($edgeId, $lang);
            }

            $seen[$key] = true;
            $labelsByEdge[$edgeId][$lang] = true;
        }

        if (!$this->strict) {
            return;
        }

        $defaultLang = $data->defaultLang();
        if (!is_string($defaultLang) || $defaultLang === '') {
            throw new StrictValidationException('Default language is required for labels.', [
                'graph' => $data->graphCode(),
            ]);
        }

        foreach (array_keys($edgesById) as $edgeId) {
            if (!isset($labelsByEdge[$edgeId][$defaultLang])) {
                throw new StrictValidationException('Required label unavailable in the default language.', [
                    'edge_id' => $edgeId,
                    'lang' => $defaultLang,
                ]);
            }
        }
    }
}
