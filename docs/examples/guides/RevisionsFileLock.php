<?php
declare(strict_types=1);

use ExecKernel\Domain\Session\SessionLockInterface;

/** Application example for cooperating PHP processes on one host. */
final class RevisionsFileLock implements SessionLockInterface
{
    /** @var array<string, resource> */
    private array $handles = [];

    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lock directory.');
        }
    }

    public function acquire(string $sessionId): bool
    {
        if (isset($this->handles[$sessionId])) {
            return false;
        }
        $path = $this->directory . '/' . hash('sha256', $sessionId) . '.lock';
        $handle = fopen($path, 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->handles[$sessionId] = $handle;
        return true;
    }

    public function release(string $sessionId): void
    {
        $handle = $this->handles[$sessionId] ?? null;
        if ($handle === null || !flock($handle, LOCK_UN)) {
            throw new RuntimeException('Lock release was not confirmed.');
        }
        fclose($handle);
        unset($this->handles[$sessionId]);
        // Keep the lock file: every writer must continue to lock the same inode.
    }
}
