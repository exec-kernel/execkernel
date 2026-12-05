<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\DTO;

use InvalidArgumentException;

final class ExecKernelRequest
{
    public function __construct(
        public readonly string $sessionId,
        public readonly int $edgeId,
        public readonly string $scenario,
        public readonly string $lang,
        public readonly int $timestamp,
        public readonly bool $persist = false,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $session = $payload['session'] ?? null;
        if (!is_string($session) || trim($session) === '') {
            throw new InvalidArgumentException('Field "session" must be a non-empty string.');
        }

        $edge = $payload['edge'] ?? null;
        if (is_numeric($edge)) {
            $edge = (int) $edge;
        }
        if (!is_int($edge)) {
            throw new InvalidArgumentException('Field "edge" must be an integer.');
        }

        $scenario = $payload['scenario'] ?? null;
        if (!is_string($scenario) || trim($scenario) === '') {
            throw new InvalidArgumentException('Field "scenario" must be a non-empty string.');
        }

        $lang = $payload['lang'] ?? null;
        if (!is_string($lang) || trim($lang) === '') {
            throw new InvalidArgumentException('Field "lang" must be a non-empty string.');
        }

        $timestamp = $payload['timestamp'] ?? null;
        if (is_numeric($timestamp)) {
            $timestamp = (int) $timestamp;
        }
        if (!is_int($timestamp)) {
            throw new InvalidArgumentException('Field "timestamp" must be an integer.');
        }

        $persist = $payload['persist'] ?? false;
        if (!is_bool($persist)) {
            throw new InvalidArgumentException('Field "persist" must be a boolean when provided.');
        }

        return new self($session, $edge, $scenario, $lang, $timestamp, $persist);
    }
}
