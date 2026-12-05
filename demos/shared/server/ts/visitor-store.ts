import { DatabaseSync } from 'node:sqlite';
import { createHash, randomBytes } from 'node:crypto';

export type Workspace = { workspaceId: string; expiresAt: number };
type Opened = { token: string; workspace: Workspace; created: boolean };
const hash = (token: string): string => createHash('sha256').update(token).digest('hex');
const valid = (token: string | undefined): token is string => typeof token === 'string' && /^[a-f0-9]{64}$/.test(token);
const seconds = (): number => Math.floor(Date.now() / 1000);

export class VisitorStore {
  constructor(private readonly db: DatabaseSync, private readonly ttl = 3600, private readonly maxVisitors = 1000) {
    if (!Number.isSafeInteger(ttl) || ttl < 1 || !Number.isSafeInteger(maxVisitors) || maxVisitors < 1) throw new Error('Invalid workspace limits');
    db.exec(`PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;
      CREATE TABLE IF NOT EXISTS visitors (token_hash TEXT PRIMARY KEY, workspace_id TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS owned_sessions (handle TEXT PRIMARY KEY, owner_hash TEXT NOT NULL REFERENCES visitors(token_hash) ON DELETE RESTRICT, engine_id TEXT NOT NULL UNIQUE, graph_code TEXT NOT NULL, expires_at INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS owned_sessions_owner ON owned_sessions(owner_hash)`);
  }
  health(): void { this.db.prepare('SELECT 1').get(); }
  private tx<T>(fn: () => T): T {
    this.db.exec('BEGIN IMMEDIATE');
    try { const result = fn(); this.db.exec('COMMIT'); return result; }
    catch (error) { try { this.db.exec('ROLLBACK'); } catch {} throw error; }
  }
  private find(token: string | undefined, now: number): Workspace | null {
    if (!valid(token)) return null;
    const row = this.db.prepare('SELECT workspace_id, expires_at FROM visitors WHERE token_hash=? AND expires_at>?').get(hash(token), now);
    return row ? { workspaceId: String(row.workspace_id), expiresAt: Number(row.expires_at) } : null;
  }
  private create(now: number): Opened {
    // Preserve expired owners with engine mappings until the application reconciles cleanup.
    this.db.prepare('DELETE FROM visitors WHERE expires_at<=? AND NOT EXISTS (SELECT 1 FROM owned_sessions WHERE owner_hash=visitors.token_hash)').run(now);
    const count = this.db.prepare('SELECT COUNT(*) AS n FROM visitors').get();
    if (Number(count?.n) >= this.maxVisitors) throw new Error('Workspace capacity reached');
    const token = randomBytes(32).toString('hex');
    const workspace = {workspaceId: randomBytes(16).toString('hex'), expiresAt: now + this.ttl};
    this.db.prepare('INSERT INTO visitors VALUES (?,?,?)').run(hash(token),workspace.workspaceId,workspace.expiresAt);
    return {token,workspace,created:true};
  }
  open(token?: string, now = seconds()): Opened {
    return this.tx(() => {
      const workspace = this.find(token, now);
      return workspace && token ? {token,workspace,created:false} : this.create(now);
    });
  }
  reset(token?: string, now = seconds()): Opened {
    return this.tx(() => {
      if (token && this.find(token,now)) this.db.prepare('DELETE FROM visitors WHERE token_hash=?').run(hash(token));
      return this.create(now);
    });
  }
  /** Trusted application input only. The browser never chooses the engine ID or owner. */
  claim(token: string, engineId: string, graphCode: string, now: number): string {
    return this.tx(() => {
      const workspace = this.find(token,now);
      if (!workspace || !engineId || !graphCode) throw new Error('Invalid ownership');
      const owner = hash(token);
      if (Number(this.db.prepare('SELECT COUNT(*) AS n FROM owned_sessions WHERE owner_hash=?').get(owner)?.n) >= 20) throw new Error('Session capacity reached');
      const handle = randomBytes(16).toString('hex');
      this.db.prepare('INSERT INTO owned_sessions VALUES (?,?,?,?,?)').run(handle,owner,engineId,graphCode,workspace.expiresAt);
      return handle;
    });
  }
  lookup(token: string, handle: string, graphCode: string, now: number): string | null {
    if (!this.find(token,now)) return null;
    const result = this.db.prepare('SELECT engine_id FROM owned_sessions WHERE handle=? AND owner_hash=? AND graph_code=? AND expires_at>?').get(handle,hash(token),graphCode,now);
    return result ? String(result.engine_id) : null;
  }
  /** Call only after confirmed engine cleanup. */
  forget(token: string, handle: string): void {
    if (valid(token)) this.db.prepare('DELETE FROM owned_sessions WHERE handle=? AND owner_hash=?').run(handle,hash(token));
  }
}
