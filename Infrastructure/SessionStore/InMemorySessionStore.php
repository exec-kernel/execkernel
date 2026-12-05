<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\SessionStore;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use ExecKernel\SessionStore\SessionStoreInterface;

final class InMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    private SessionStatePersistenceSerializer $serializer;

    /**
     * @param array<string, array<string, mixed>|SessionState> $sessions
     */
    public function __construct(array $sessions = [], ?SessionStatePersistenceSerializer $serializer = null)
    {
        $this->serializer = $serializer ?? new SessionStatePersistenceSerializer();

        foreach ($sessions as $sessionId => $payload) {
            if ($payload instanceof SessionState) {
                $this->sessions[$sessionId] = $this->serializer->serialize($payload);
                continue;
            }

            if (is_array($payload)) {
                $normalized = $this->serializer->normalize($payload);
                $this->serializer->assertSessionId($normalized, (string) $sessionId);
                $this->serializer->deserialize($normalized);
                $this->sessions[$sessionId] = $normalized;
                continue;
            }

            throw new \ExecKernel\Exception\InvalidSessionStateException(['reason' => 'session_seed_invalid']);
        }
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $this->sessions[$sessionId] = $this->serializer->serialize($state);

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        $payload = $this->sessions[$sessionId] ?? null;
        if (!is_array($payload)) {
            return null;
        }

        return $this->serializer->deserialize($payload);
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }
}
