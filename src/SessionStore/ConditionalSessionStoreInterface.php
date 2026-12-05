<?php
declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionState;

/** Optional conditional-write capability; requires a cooperating lock/provider. */
interface ConditionalSessionStoreInterface extends SessionStoreInterface
{
    public function supportsConditionalWrites(): bool;

    public function getStateHash(SessionState $state): string;

    /** A non-null expected hash must match the current persisted state. */
    public function saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult;

    /** Create only if the key is still absent at commit time. */
    public function createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult;
}
