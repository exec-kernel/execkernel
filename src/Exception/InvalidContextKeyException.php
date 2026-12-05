<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidContextKeyException extends SecurityException
{
    /**
     * @param array<int|string, mixed> $invalidKeys
     */
    public function __construct(array $invalidKeys)
    {
        parent::__construct(
            ekCode: 'EK-SEC-CTX-001',
            message: 'Clave de contexto inválida o prohibida.',
            context: ['invalid_keys' => self::sanitizeKeys($invalidKeys)],
        );
    }

    /**
     * @param array<int|string, mixed> $keys
     *
     * @return array<int, string>
     */
    private static function sanitizeKeys(array $keys): array
    {
        $sanitized = [];

        foreach ($keys as $key) {
            $sanitized[] = self::sanitizeKey($key);
        }

        return $sanitized;
    }

    private static function sanitizeKey(mixed $key): string
    {
        if (is_int($key)) {
            return (string) $key;
        }

        if (!is_string($key)) {
            return '[invalid]';
        }

        $clean = preg_replace('/[^a-zA-Z0-9_.:-]/', '?', $key) ?? $key;

        if ($clean === '') {
            return '[redacted]';
        }

        if (strlen($clean) > 64) {
            return substr($clean, 0, 61) . '...';
        }

        return $clean;
    }
}
