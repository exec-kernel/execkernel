const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { ExecKernelClient, ExecKernelError } = require('/app/technical-support/node_modules/@execkernel/sdk');

async function main() {
  const baseUrl = 'http://showcase-engine-http:8081';
  const unauth = await fetch(baseUrl + '/execkernel/session/start', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({flow:'showcase-prep-smoke'})});
  assert.equal(unauth.status,401);
  assert.equal((await unauth.json()).error.code,'EK-API-003');
  assert.equal((await fetch(baseUrl+'/')).status,404);
  assert.equal((await fetch(baseUrl+'/healthz')).status,200);
  const client = new ExecKernelClient({baseUrl,flowId:'showcase-prep-smoke',apiKey:readFileSync('/run/showcase/api-token','utf8').trim(),lang:'en'});
  const graph = await client.inspect();
  assert.equal(graph.nodes.length,3);
  assert.equal(graph.edges.length,2);
  for (const [score,allowed,blocked,node,output] of [[15,10,20,2,'Passed'],[5,20,10,3,'Review']]) {
    const session = await client.startSession({score});
    const id = session.sessionId;
    assert.ok(id);
    try {
      assert.equal(session.currentNode.edges.find(e=>e.id===allowed).availability,'available');
      assert.equal(session.currentNode.edges.find(e=>e.id===blocked).availability,'blocked');
      await assert.rejects(session.selectEdge(blocked),error=>error instanceof ExecKernelError && error.ekCode==='EK-SEC-NAV-002');
      const restored = await client.restoreSession(id);
      assert.equal(restored.currentNode.nodeId,1);
      const end = await restored.selectEdge(allowed);
      assert.equal(end.type,'terminal');
      assert.equal(end.nodeId,node);
      assert.equal(end.outputs[0].content,output);
      assert.equal((await client.restoreSession(id)).currentPayload.nodeId,node);
      await client.status(id);
    } finally { assert.equal(await client.destroy(id),true); }
  }
  console.log('PRIVATE_HTTP_SDK_PASS');
}
main().catch(error=>{ console.error(error.name, error instanceof assert.AssertionError ? 'assertion failed' : 'runtime probe failed'); process.exitCode=1; });
