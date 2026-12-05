<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\DeclarativeArray;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\SessionIntegrityInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\SerializationException;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Infrastructure\Loader\GraphJsonRootGuard;
use JsonException;

final class SessionStatePersistenceSerializer
{
    public function __construct(private readonly ?ContextValidationPolicy $contextPolicy = null)
    {
    }

    /**
     * @param array<string, mixed>|null $timeSnapshot
     * @return array<string, mixed>
     */
    public function serialize(
        SessionState $state,
        ?string $graphCode = null,
        ?string $engineVersion = null,
        ?array $timeSnapshot = null,
    ): array {
        if ($graphCode !== null) {
            $state->assertGraphCode($graphCode);
        }
        $payload = $state->toArray();
        $payload['engine_version'] = $engineVersion;
        $payload['time_snapshot'] = $timeSnapshot;

        $normalized = $this->normalize($payload);
        // Do not acknowledge a state the configured reader cannot restore.
        $restored = SessionState::fromArray($normalized, $this->contextPolicy);
        if ($restored->toArray() !== $state->toArray()) {
            throw new SerializationException(['reason' => 'session_roundtrip_mismatch']);
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function deserialize(
        array $payload,
        ?ContextValidationPolicy $contextPolicy = null,
        ?SessionIntegrityInterface $integrity = null,
        ?string $signature = null,
    ): SessionState {
        return SessionState::fromArray(
            $this->normalize($payload),
            $contextPolicy ?? $this->contextPolicy,
            $integrity,
            $signature,
        );
    }

    /**
     * Normalize legacy absolute timestamps and reject incomplete snapshots.
     * The domain model's defaults are not a recovery policy.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function normalize(array $payload): array
    {
        try {
            $payload = DeclarativeArray::snapshot($payload);
        } catch (GraphValidationException) {
            throw new SerializationException(['reason' => 'session_non_declarative_payload']);
        }

        foreach (['context', 'history'] as $field) {
            if (!array_key_exists($field, $payload) || !is_array($payload[$field])) {
                throw new InvalidSessionStateException(['reason' => 'session_missing_or_invalid_field', 'field' => $field]);
            }
        }

        foreach (['edges', 'nodes'] as $field) {
            if (!array_key_exists($field, $payload['history'])
                || !is_array($payload['history'][$field])
                || !array_is_list($payload['history'][$field])) {
                throw new InvalidSessionStateException(['reason' => 'session_incomplete_history', 'field' => $field]);
            }
        }

        foreach (['created_at', 'updated_at', 'last_transition_at'] as $field) {
            $payload[$field] = $this->normalizeTimestamp($payload[$field] ?? null, $field);
        }
        // Reject non-finite numbers, invalid UTF-8, or lossy JSON configuration
        // for both memory and filesystem stores. No coercion on recovery.
        $this->encode($payload);

        return $payload;
    }

    /** @internal Encode a normalized declarative snapshot without losing numeric types. */
    public function encode(array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            if (json_decode($json, true, 512, JSON_THROW_ON_ERROR) !== $payload) {
                throw new SerializationException(['reason' => 'session_json_roundtrip_mismatch']);
            }
            return $json;
        } catch (JsonException) {
            throw new SerializationException(['reason' => 'session_encode_failed']);
        }
    }

    /** Parse JSON before hydration; do not silently accept overwritten keys. */
    public function decode(string $json): array
    {
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (!str_starts_with(ltrim($json), '{') || !is_array($payload)) {
                throw new SerializationException(['reason' => 'session_payload_invalid']);
            }
            GraphJsonRootGuard::assertUnique($json);
            // JSON integer literals outside PHP's range must not silently
            // become floats. A genuine JSON float remains a float.
            if (json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) !== $payload) {
                throw new SerializationException(['reason' => 'session_json_integer_overflow']);
            }
            return $payload;
        } catch (JsonException|ImporterParseException) {
            throw new SerializationException(['reason' => 'session_decode_failed']);
        }
    }

    /** Session identity, when embedded, must confirm the requested lookup key. */
    public function assertSessionId(array $payload, string $sessionId): void
    {
        if (array_key_exists('session_id', $payload) && $payload['session_id'] !== $sessionId) {
            throw new InvalidSessionStateException(['reason' => 'session_persisted_identity_mismatch']);
        }
    }

    private function normalizeTimestamp(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $date = (new DateTimeEvaluator('UTC'))->toDateTime(trim($value));
            if ($date !== null) {
                return $date->getTimestamp();
            }
        }

        throw new InvalidSessionStateException(['reason' => 'session_invalid_timestamp', 'field' => $field]);
    }
}
