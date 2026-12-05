<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionBoundIntegrityInterface;
use ExecKernel\Domain\Session\SessionIntegrityInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SessionIntegrityException;

final class SignedSessionStore implements SessionStoreInterface
{
    private readonly SessionBoundIntegrityInterface $integrity;

    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly SessionSignatureStoreInterface $signatureStore,
        SessionIntegrityInterface $integrity,
    ) {
        if (!$integrity instanceof SessionBoundIntegrityInterface) {
            throw new \InvalidArgumentException('A signed store requires session-bound integrity.');
        }
        // An inner CAS lock would cover only the state, not the pair.
        // Place the cooperating lock outside the signed store instead.
        if ($store instanceof ConditionalSessionStoreInterface && $store->supportsConditionalWrites()) {
            throw new \InvalidArgumentException('Place conditional persistence outside the signed store.');
        }
        $this->integrity = $integrity;
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        try {
            $signature = $this->integrity->signForSession($sessionId, $state);
            if ($signature === '') {
                throw new SessionIntegrityException('signature_missing');
            }
        } catch (SessionIntegrityException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new SessionIntegrityException('signature_generation_failed');
        }

        $result = $this->store->save($sessionId, $state);
        // Do not change the previous seal for an unconfirmed state.
        if (!$result->persisted) {
            return $result;
        }
        if ($result->state->toArray() !== $state->toArray()) {
            throw new SessionIntegrityException('signature_state_unconfirmed', [
                'session_id' => $sessionId,
            ]);
        }

        try {
            $this->signatureStore->saveSignature($sessionId, $signature);
            $stored = $this->signatureStore->loadSignature($sessionId);
            if ($stored === null || !hash_equals($signature, $stored)) {
                throw new \RuntimeException('Signature acknowledgement mismatch.');
            }
        } catch (\Throwable) {
            // The state is already acknowledged. Do not claim rollback,
            // blindly retry, erase evidence, or report a confirmed pair.
            throw new SessionIntegrityException('signature_persist_failed', [
                'session_id' => $sessionId,
                'state_write_confirmed' => true,
            ]);
        }

        return $result;
    }

    public function load(string $sessionId): ?SessionState
    {
        $state = $this->store->load($sessionId);
        if ($state === null) {
            return null;
        }

        try {
            $signature = $this->signatureStore->loadSignature($sessionId);
        } catch (\Throwable) {
            throw new SessionIntegrityException('signature_lookup_failed', [
                'session_id' => $sessionId,
            ]);
        }

        if ($signature === null || $signature === '') {
            throw new SessionIntegrityException('signature_missing', [
                'session_id' => $sessionId,
            ]);
        }

        try {
            $valid = $this->integrity->verifyForSession($sessionId, $state, $signature);
        } catch (\Throwable) {
            throw new SessionIntegrityException('signature_verification_failed', [
                'session_id' => $sessionId,
            ]);
        }
        if (!$valid) {
            throw new SessionIntegrityException('signature_invalid', [
                'session_id' => $sessionId,
            ]);
        }

        return $state;
    }

    public function delete(string $sessionId): void
    {
        $this->store->delete($sessionId);

        try {
            $this->signatureStore->deleteSignature($sessionId);
            if ($this->signatureStore->loadSignature($sessionId) !== null) {
                throw new \RuntimeException('Signature deletion acknowledgement mismatch.');
            }
        } catch (\Throwable) {
            throw new SessionIntegrityException('signature_delete_failed', [
                'session_id' => $sessionId,
                'state_delete_confirmed' => true,
            ]);
        }
    }
}
