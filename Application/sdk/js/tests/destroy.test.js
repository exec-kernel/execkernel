const test = require('node:test');
const assert = require('node:assert/strict');
const ExecKernelClient = require('../src/ExecKernelClient');
const ExecKernelError = require('../src/ExecKernelError');

const makeClient = (fetchImpl, options = {}) => new ExecKernelClient({
  baseUrl: 'https://example.test',
  flowId: 'demo-flow',
  fetchImpl,
  ...options,
});

test('destroy encodes the session ID, sends DELETE without a body, and preserves headers and HTTP events', async () => {
  const calls = [];
  const events = [];
  const client = makeClient(async (url, options) => {
    calls.push({ url, options });
    return { ok: true, status: 200, json: async () => ({ deleted: true }) };
  }, { apiKey: 'test-token', correlationId: 'trace-demo' });

  client.on('http:request', (data) => events.push(data));
  client.on('http:response', (data) => events.push(data));

  const sessionId = 'session +?#';
  const url = 'https://example.test/execkernel/session/session%20%2B%3F%23';
  assert.equal(await client.destroy(sessionId), true);
  assert.deepEqual(calls, [{
    url,
    options: {
      method: 'DELETE',
      redirect: 'manual',
      headers: {
        'Content-Type': 'application/json',
        Authorization: 'Bearer test-token',
        'X-Correlation-Id': 'trace-demo',
        'X-Session-Id': sessionId,
      },
    },
  }]);
  assert.deepEqual(events, [
    { method: 'DELETE', endpoint: '/execkernel/session/{session_id}' },
    { method: 'DELETE', endpoint: '/execkernel/session/{session_id}', status: 200 },
  ]);
});

test('destroy delegates idempotence to the server without changing local snapshots', async () => {
  let calls = 0;
  const client = makeClient(async () => {
    calls++;
    return { ok: true, status: 200, json: async () => ({ deleted: true }) };
  });
  const session = await client.restoreSession({
    sessionId: 'session-demo',
    state: { current_node: 1 },
    payload: { type: 'node', nodeId: 1, edges: [] },
  });
  const before = session.export();
  assert.equal(await client.destroy('session-demo'), true);
  assert.equal(await client.destroy('session-demo'), true);
  assert.equal(calls, 2);
  assert.deepEqual(session.export(), before);
});

test('destroy returns false unless deletion is explicitly confirmed', async () => {
  for (const body of [{ deleted: false }, {}, { deleted: 'true' }]) {
    const client = makeClient(async () => ({ ok: true, status: 200, json: async () => body }));
    assert.equal(await client.destroy('session-demo'), false);
  }
});

test('destroy rejects invalid identifiers before HTTP and emits a typed error', async () => {
  const client = makeClient(async () => assert.fail('HTTP must not run'));
  const errors = [];
  client.on('session:error', (error) => errors.push(error));
  for (const id of [undefined, null, '', '  ', 42, {}]) {
    await assert.rejects(() => client.destroy(id), (error) => {
      assert.ok(error instanceof ExecKernelError);
      assert.equal(error.ekCode, 'EK-INPUT-400');
      assert.notEqual(errors.at(-1), error);
      assert.equal(errors.at(-1).ekCode,error.ekCode);
      return true;
    });
  }
  assert.equal(errors.length, 6);
});

test('destroy preserves remote EK-CODE, HTTP status and trace on failure', async () => {
  const client = makeClient(async () => ({
    ok: false,
    status: 429,
    json: async () => ({
      error: { code: 'EK-RATE-429', message: 'Rate limit exceeded', details: { http: 429, trace_id: 'trace-delete' } },
    }),
  }));
  const errors = [];
  client.on('session:error', (error) => errors.push(error));
  await assert.rejects(() => client.destroy('session-demo'), (error) => {
    assert.ok(error instanceof ExecKernelError);
    assert.equal(error.ekCode, 'EK-RATE-429');
    assert.deepEqual(error.context, { http: 429, trace_id: 'trace-delete' });
    assert.notEqual(errors[0], error);
    assert.equal(errors[0].ekCode,error.ekCode);
    assert.deepEqual(errors[0].context,error.context);
    return true;
  });
  assert.equal(errors.length, 1);
});

test('destroy propagates network errors', async () => {
  const client = makeClient(async () => { throw new Error('network offline'); });
  await assert.rejects(() => client.destroy('session-demo'), (error) => {
    assert.ok(error instanceof ExecKernelError);
    assert.equal(error.type, 'NetworkError');
    assert.equal(error.ekCode, 'EK-EXTERNAL-000');
    return true;
  });
});
