<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Mermaid;

use ExecKernel\Exception\MermaidSyntaxError;
use InvalidArgumentException;

/**
 * Envelope for the generated reversible projection. No second graph grammar.
 * Base64 is transport encoding, not encryption or authentication.
 */
final class MermaidDocument
{
    private const HEADER = '%% execkernel-rich: 1';
    private const VIEW = '%% execkernel-view: ';
    private const DSL = '%% execkernel-dsl: ';
    private const CHUNK_SIZE = 120;
    private const MAX_DSL_BYTES = 8 * 1024 * 1024;

    public static function encode(string $projection, string $dsl, ?string $lang): string
    {
        if (strlen($dsl) > self::MAX_DSL_BYTES) {
            throw new InvalidArgumentException('Rich Mermaid DSL exceeds the 8 MiB transport limit.');
        }
        $lines = explode("\n", rtrim($projection, "\n"));
        $header = array_shift($lines);
        $metadata = [
            self::HEADER,
            self::VIEW . base64_encode(json_encode($lang, JSON_THROW_ON_ERROR)),
        ];
        foreach (str_split(base64_encode($dsl), self::CHUNK_SIZE) as $chunk) {
            $metadata[] = self::DSL . $chunk;
        }
        return implode("\n", [$header, ...$metadata, ...$lines]) . "\n";
    }

    /** @return null|array{dsl:string,lang:?string,projection:string,orientation:string} */
    public static function extract(array $lines): ?array
    {
        $hasMarker = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*%%\s*execkernel-(?:rich|view|dsl)\b/i', $line) === 1) {
                $hasMarker = true;
                break;
            }
        }
        if (!$hasMarker) {
            return null;
        }

        // No fallback to plain import when the rich envelope is malformed.
        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
        $header = array_shift($lines);
        if (!is_string($header) || preg_match('/^flowchart (TD|LR)$/D', $header, $match) !== 1
            || array_shift($lines) !== self::HEADER) {
            self::fail('invalid_rich_header');
        }
        $view = array_shift($lines);
        if (!is_string($view) || !str_starts_with($view, self::VIEW)) {
            self::fail('missing_rich_view');
        }
        $viewValue = self::decode(substr($view, strlen(self::VIEW)), 'invalid_rich_view');
        try {
            $lang = json_decode($viewValue, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::fail('invalid_rich_view');
        }
        if ($lang !== null && !is_string($lang)) {
            self::fail('invalid_rich_view');
        }

        $chunks = [];
        $encodedSize = 0;
        $at = 0;
        while (isset($lines[$at]) && str_starts_with($lines[$at], self::DSL)) {
            $chunk = substr($lines[$at++], strlen(self::DSL));
            if ($chunk === '' || strlen($chunk) > self::CHUNK_SIZE) {
                self::fail('invalid_rich_chunk');
            }
            $encodedSize += strlen($chunk);
            if ($encodedSize > 4 * (int) ceil(self::MAX_DSL_BYTES / 3)) {
                self::fail('rich_dsl_too_large');
            }
            $chunks[] = $chunk;
        }
        if ($chunks === []) {
            self::fail('missing_rich_dsl');
        }
        $dsl = self::decode(implode('', $chunks), 'invalid_rich_dsl_encoding');
        if (strlen($dsl) > self::MAX_DSL_BYTES) {
            self::fail('rich_dsl_too_large');
        }

        return [
            'dsl' => $dsl,
            'lang' => $lang,
            'projection' => implode("\n", [$header, ...array_slice($lines, $at)]) . "\n",
            'orientation' => $match[1],
        ];
    }

    public static function normalizedProjection(string $projection): string
    {
        $lines = preg_split('/\r?\n/', $projection) ?: [];
        return implode("\n", array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''))) . "\n";
    }

    private static function decode(string $value, string $reason): string
    {
        $decoded = base64_decode($value, true);
        if ($decoded === false || base64_encode($decoded) !== $value) {
            self::fail($reason);
        }
        return $decoded;
    }

    private static function fail(string $reason): never
    {
        // Avoid dumping the embedded graph (which may contain secrets).
        throw new MermaidSyntaxError(['reason' => $reason]);
    }
}
