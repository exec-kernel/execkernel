<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

use DateTimeImmutable;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\TemporalValidationException;

final class SessionExpirationPolicy
{
    public function __construct(
        public readonly ?int $ttl = null,
        public readonly ?int $idleTtl = null,
        public readonly ?int $hardExpiration = null,
    ) {
        $this->assertValid();
    }

    public function evaluate(SessionState $state, DateTimeImmutable $now): SessionExpirationResult
    {
        $timestamp = $now->getTimestamp();
        $this->assertTemporalOrder($state, $timestamp);
        $age = self::elapsed($state->createdAt, $timestamp);
        $idleAge = self::elapsed($state->updatedAt, $timestamp);
        $context = [
            'created_at' => $state->createdAt,
            'last_activity_at' => $state->updatedAt,
            'session_age' => $age,
            'ttl' => $this->ttl,
            'idle_age' => $idleAge,
            'idle_ttl' => $this->idleTtl,
            'hard_expiration' => $this->hardExpiration,
            // Observation time; not an assertion of when a scheduler fired.
            'expired_at' => $timestamp,
        ];

        // Stable precedence when several limits have already been reached.
        if ($this->hardExpiration !== null && $timestamp >= $this->hardExpiration) {
            return SessionExpirationResult::expired('hard_deadline', $context);
        }
        if ($this->ttl !== null && $age >= $this->ttl) {
            return SessionExpirationResult::expired('ttl', $context);
        }
        if ($this->idleTtl !== null && $idleAge >= $this->idleTtl) {
            return SessionExpirationResult::expired('idle_timeout', $context);
        }

        return SessionExpirationResult::active();
    }

    public function assertTemporalOrder(SessionState $state, int $timestamp): void
    {
        if ($timestamp < $state->updatedAt) {
            throw new TemporalValidationException(
                'session',
                'Timestamp de evaluación anterior a la última actividad.',
                [
                    'created_at' => $state->createdAt,
                    'updated_at' => $state->updatedAt,
                    'last_transition_at' => $state->lastTransitionAt,
                    'timestamp' => $timestamp,
                ],
            );
        }
    }

    /** Saturate diagnostic ages only if the signed integer difference overflows. */
    private static function elapsed(int $since, int $now): int
    {
        $elapsed = $now - $since;
        return is_int($elapsed) ? $elapsed : PHP_INT_MAX;
    }

    private function assertValid(): void
    {
        foreach ([
            'ttl' => $this->ttl,
            'idle_ttl' => $this->idleTtl,
        ] as $field => $value) {
            if ($value === null) {
                continue;
            }

            if (!is_int($value) || $value < 0) {
                throw new InvalidSessionStateException([
                    'reason' => 'session_expiration_policy_invalid',
                    'field' => $field,
                    'value' => $value,
                ]);
            }
        }
    }
}
