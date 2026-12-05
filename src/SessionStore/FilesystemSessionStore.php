<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\DependencyFailureException;

final class FilesystemSessionStore implements SessionStoreInterface
{
    private SessionStatePersistenceSerializer $serializer;
    private string $directory;

    public function __construct(string $directory, ?SessionStatePersistenceSerializer $serializer = null)
    {
        $normalized = rtrim($directory, DIRECTORY_SEPARATOR);
        if ($normalized === '') {
            throw new DependencyFailureException(['reason' => 'session_store_dir_empty']);
        }

        if (!is_dir($normalized) && !@mkdir($normalized, 0700, true) && !is_dir($normalized)) {
            throw new DependencyFailureException([
                'reason' => 'session_store_dir_create_failed',
                'directory' => $normalized,
            ]);
        }

        $this->directory = $normalized;
        $this->serializer = $serializer ?? new SessionStatePersistenceSerializer();
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $payload = $this->serializer->serialize($state);
        $payload['session_id'] = $sessionId;

        $encoded = $this->serializer->encode($payload);
        $path = $this->pathFor($sessionId);
        $this->assertDirectory();
        $this->existsAsRegularFile($path, $sessionId);
        // Each writer owns an exclusive temporary file in the destination
        // directory. A shared .tmp path permits a rival writer to truncate
        // the inode after it has already been renamed into place.
        $tmpPath = $path . '.tmp.' . bin2hex(random_bytes(16));
        $handle = @fopen($tmpPath, 'xb');
        if ($handle === false) {
            throw new DependencyFailureException([
                'reason' => 'session_write_failed',
                'session_id' => $sessionId,
                'path' => $tmpPath,
            ]);
        }

        $committed = false;
        try {
            $written = @fwrite($handle, $encoded);
            $closed = @fclose($handle);
            $handle = null;
            if ($written !== strlen($encoded) || !$closed) {
                throw new DependencyFailureException([
                    'reason' => 'session_write_failed',
                    'session_id' => $sessionId,
                    'path' => $tmpPath,
                ]);
            }
            if (!@rename($tmpPath, $path)) {
                throw new DependencyFailureException([
                    'reason' => 'session_commit_failed',
                    'session_id' => $sessionId,
                    'path' => $path,
                ]);
            }
            $committed = true;
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (!$committed) {
                @unlink($tmpPath);
            }
        }

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        $path = $this->pathFor($sessionId);
        $this->assertDirectory();
        if (!$this->existsAsRegularFile($path, $sessionId)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new DependencyFailureException([
                'reason' => 'session_read_failed',
                'session_id' => $sessionId,
                'path' => $path,
            ]);
        }

        $payload = $this->serializer->decode($contents);
        $this->serializer->assertSessionId($payload, $sessionId);
        return $this->serializer->deserialize($payload);
    }

    public function delete(string $sessionId): void
    {
        $path = $this->pathFor($sessionId);
        $this->assertDirectory();
        if (!$this->existsAsRegularFile($path, $sessionId)) {
            return;
        }

        if (!@unlink($path)) {
            throw new DependencyFailureException([
                'reason' => 'session_delete_failed',
                'session_id' => $sessionId,
                'path' => $path,
            ]);
        }
    }

    private function assertDirectory(): void
    {
        clearstatcache(true, $this->directory);
        if (!is_dir($this->directory) || !is_readable($this->directory) || !is_executable($this->directory)) {
            throw new DependencyFailureException(['reason' => 'session_store_dir_unavailable', 'directory' => $this->directory]);
        }
    }

    private function existsAsRegularFile(string $path, string $sessionId): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return false;
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new DependencyFailureException(['reason' => 'session_path_not_regular_file', 'session_id' => $sessionId]);
        }
        return true;
    }

    private function pathFor(string $sessionId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $sessionId) . '.json';
    }
}
