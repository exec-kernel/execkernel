import { DatabaseSync } from 'node:sqlite';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, it, expect } from 'vitest';
import { VisitorStore } from './visitor-store';

describe('visitor ownership', () => {
  it('isolates owners and graphs and refuses reset with outstanding mappings', () => {
    const db = new DatabaseSync(':memory:');
    const store = new VisitorStore(db,100,4);
    const a = store.open(undefined,1000);
    const b = store.open(undefined,1000);
    expect(a.workspace).not.toEqual(b.workspace);
    expect(store.open(a.token,1001)).toEqual({...a,created:false});
    expect(db.prepare('SELECT token_hash FROM visitors LIMIT 1').get()?.token_hash).not.toBe(a.token);
    const handle = store.claim(a.token,'synthetic-engine-session','graph-a',1001);
    expect(store.lookup(a.token,handle,'graph-a',1002)).toBe('synthetic-engine-session');
    expect(store.lookup(b.token,handle,'graph-a',1002)).toBeNull();
    expect(store.lookup(a.token,handle,'graph-b',1002)).toBeNull();
    store.forget(b.token,handle);
    expect(store.lookup(a.token,handle,'graph-a',1002)).toBe('synthetic-engine-session');
    expect(() => store.reset(a.token,1003)).toThrow();
    expect(store.lookup(a.token,handle,'graph-a',1003)).toBe('synthetic-engine-session');
    store.forget(a.token,handle);
    expect(store.lookup(a.token,handle,'graph-a',1004)).toBeNull();
    expect(store.reset(a.token,1004).workspace).not.toEqual(a.workspace);
    expect(store.open(b.token,1005).workspace).toEqual(b.workspace);
    expect(store.open(a.token,1005).workspace).not.toEqual(a.workspace);
    db.close();
  });

  it('bounds visitors, expires empty workspaces, and keeps unreconciled mappings', () => {
    const db = new DatabaseSync(':memory:');
    const store = new VisitorStore(db,10,2);
    const a = store.open(undefined,100);
    const handle = store.claim(a.token,'engine-a','graph-a',101);
    const b = store.open(undefined,100);
    expect(() => store.open(undefined,102)).toThrow('Workspace capacity reached');
    expect(store.lookup(a.token,handle,'graph-a',110)).toBeNull();
    expect(store.open(b.token,110).workspace).not.toEqual(b.workspace);
    expect(db.prepare('SELECT COUNT(*) AS n FROM owned_sessions').get()?.n).toBe(1);
    store.forget(a.token,handle);
    store.open(undefined,111);
    expect(db.prepare('SELECT COUNT(*) AS n FROM owned_sessions').get()?.n).toBe(0);
    db.close();
  });

  it('restores persisted workspace across connections', () => {
    const dir=mkdtempSync(join(tmpdir(),'showcase-test-'));
    try {
      const path=join(dir,'store.sqlite');
      const db1=new DatabaseSync(path);
      const a=new VisitorStore(db1,10).open(undefined,100);
      db1.close();
      const db2=new DatabaseSync(path);
      expect(new VisitorStore(db2,10).open(a.token,101).workspace).toEqual(a.workspace);
      db2.close();
    } finally { rmSync(dir,{recursive:true,force:true}); }
  });
});
