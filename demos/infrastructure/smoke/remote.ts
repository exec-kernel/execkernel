import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { ExecKernelClient, ExecKernelError } from '@execkernel/sdk';

async function main(): Promise<void> {
  const apiKey = readFileSync('/run/showcase/api-token', 'utf8').trim();
  const client = new ExecKernelClient({
    baseUrl: 'http://api-web:8080',
    flowId: 'showcase-prep-smoke',
    apiKey,
    lang: 'en'
  });
  const graph = await client.inspect();
  assert.equal(graph.nodes.length, 3);
  assert.equal(graph.edges.length, 2);
  for (const [score, allowed, blocked, node, output] of [
    [15, 10, 20, 2, 'Passed'],
    [5, 20, 10, 3, 'Review']
  ] as const) {
    const session = await client.startSession({ score });
    const id = session.sessionId;
    assert.ok(id);
    try {
      assert.equal(session.currentNode?.edges.find(e => e.id === allowed)?.availability, 'available');
      assert.equal(session.currentNode?.edges.find(e => e.id === blocked)?.availability, 'blocked');
      await assert.rejects(session.selectEdge(blocked), (error: unknown) =>
        error instanceof ExecKernelError && error.ekCode === 'EK-SEC-NAV-002');
      const restored = await client.restoreSession(id);
      assert.equal(restored.currentNode?.nodeId, 1);
      const end = await restored.selectEdge(allowed);
      assert.equal(end.type, 'terminal');
      if (end.type !== 'terminal') throw new Error('Expected terminal');
      assert.equal(end.nodeId, node);
      assert.equal(end.outputs[0]?.content, output);
      assert.equal((await client.restoreSession(id)).currentPayload?.nodeId, node);
      await client.status(id);
    } finally {
      assert.equal(await client.destroy(id), true);
    }
  }
  console.log('JS_HTTP_SMOKE_PASS');
}

main().catch((err: unknown) => {
  // Avoid exposing response contents or credentials in smoke logs.
  console.error(err instanceof Error ? err.name : 'Unknown error');
  process.exitCode = 1;
});
