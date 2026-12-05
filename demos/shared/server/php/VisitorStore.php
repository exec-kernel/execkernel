<?php
declare(strict_types=1);

namespace Showcase\Infrastructure;

use PDO;
use RuntimeException;
use Throwable;

final class VisitorStore
{
    public function __construct(private readonly PDO $db, private readonly int $ttl = 3600, private readonly int $maxVisitors = 1000)
    {
        if ($ttl < 1 || $maxVisitors < 1) throw new RuntimeException('Invalid workspace limits');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON');
        $db->exec('CREATE TABLE IF NOT EXISTS visitors (
          token_hash TEXT PRIMARY KEY, workspace_id TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL
        ); CREATE TABLE IF NOT EXISTS owned_sessions (
          handle TEXT PRIMARY KEY, owner_hash TEXT NOT NULL REFERENCES visitors(token_hash) ON DELETE RESTRICT,
          engine_id TEXT NOT NULL UNIQUE, graph_code TEXT NOT NULL, expires_at INTEGER NOT NULL
        ); CREATE INDEX IF NOT EXISTS owned_sessions_owner ON owned_sessions(owner_hash)');
    }

    public function health(): void { $this->db->query('SELECT 1')->fetchColumn(); }

    private function validToken(?string $token): bool
    {
        return $token !== null && preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function transaction(callable $callback): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $callback();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            try { $this->db->exec('ROLLBACK'); } catch (Throwable) {}
            throw $error;
        }
    }

    private function find(?string $token, int $now): ?array
    {
        if (!$this->validToken($token)) return null;
        $row = $this->query('SELECT workspace_id, expires_at FROM visitors WHERE token_hash=? AND expires_at>?', [hash('sha256', $token), $now])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['workspaceId' => $row['workspace_id'], 'expiresAt' => (int) $row['expires_at']];
    }

    private function create(int $now): array
    {
        // A workspace with owned engine sessions requires explicit cleanup by the app.
        // Do not drop its ownership records before engine cleanup is confirmed.
        $this->query('DELETE FROM visitors WHERE expires_at<=? AND NOT EXISTS
            (SELECT 1 FROM owned_sessions WHERE owner_hash=visitors.token_hash)', [$now]);
        if ((int) $this->db->query('SELECT COUNT(*) FROM visitors')->fetchColumn() >= $this->maxVisitors) {
            throw new RuntimeException('Workspace capacity reached');
        }
        $token = bin2hex(random_bytes(32));
        $workspace = ['workspaceId'=>bin2hex(random_bytes(16)), 'expiresAt'=>$now + $this->ttl];
        $this->query('INSERT INTO visitors VALUES (?,?,?)', [hash('sha256', $token), $workspace['workspaceId'], $workspace['expiresAt']]);
        return ['token'=>$token, 'workspace'=>$workspace, 'created'=>true];
    }

    public function open(?string $token, ?int $now = null): array
    {
        $now ??= time();
        return $this->transaction(function () use ($token,$now): array {
            $workspace = $this->find($token, $now);
            return $workspace === null ? $this->create($now) : ['token'=>$token,'workspace'=>$workspace,'created'=>false];
        });
    }

    public function reset(?string $token, ?int $now = null): array
    {
        $now ??= time();
        return $this->transaction(function () use ($token,$now): array {
            if ($this->find($token, $now) !== null) {
                // RESTRICT protects owned sessions until the application's cleanup succeeds.
                $this->query('DELETE FROM visitors WHERE token_hash=?', [hash('sha256', $token)]);
            }
            return $this->create($now);
        });
    }

    /** Internal adapter API. Never accept an engine ID or owner from untrusted UI input. */
    public function claim(string $token, string $engineId, string $graphCode, int $now): string
    {
        return $this->transaction(function () use ($token,$engineId,$graphCode,$now): string {
            $workspace = $this->find($token,$now);
            if ($workspace === null || $engineId === '' || $graphCode === '') throw new RuntimeException('Invalid ownership');
            $owner = hash('sha256',$token);
            if ((int) $this->query('SELECT COUNT(*) FROM owned_sessions WHERE owner_hash=?',[$owner])->fetchColumn() >= 20) throw new RuntimeException('Session capacity reached');
            $handle = bin2hex(random_bytes(16));
            $this->query('INSERT INTO owned_sessions VALUES (?,?,?,?,?)',[$handle,$owner,$engineId,$graphCode,$workspace['expiresAt']]);
            return $handle;
        });
    }

    public function lookup(string $token, string $handle, string $graphCode, int $now): ?string
    {
        if ($this->find($token,$now) === null) return null;
        $id = $this->query('SELECT engine_id FROM owned_sessions WHERE handle=? AND owner_hash=? AND graph_code=? AND expires_at>?',[$handle,hash('sha256',$token),$graphCode,$now])->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    /** Call only after the engine session has been destroyed or reconciled. */
    public function forget(string $token, string $handle): void
    {
        if ($this->validToken($token)) $this->query('DELETE FROM owned_sessions WHERE handle=? AND owner_hash=?',[$handle,hash('sha256',$token)]);
    }
}
