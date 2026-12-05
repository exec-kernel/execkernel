const test = require('node:test');
const assert = require('node:assert/strict');

const ExecKernelClient = require('../src/ExecKernelClient');
const Session = require('../src/Session');
const EventEmitter = require('../src/EventEmitter');

test('Session export/import restores snapshot fields', () => {
  const payload = { type: 'node', nodeId: 3, edges: [] };
  const session = new Session({
    sessionId: 'session-123',
    state: { node_id: 3 },
    payload,
    transport: null,
    emitter: null,
    flowId: 'flow-abc',
    lang: 'es',
  });

  const snapshot = session.export();
  const restored = new Session({
    sessionId: 'placeholder',
    state: {},
    payload: null,
    transport: null,
    emitter: null,
    flowId: 'flow-placeholder',
    lang: 'en',
  });

  restored.import(snapshot);

  assert.equal(restored.sessionId, 'session-123');
  assert.equal(restored.flowId, 'flow-abc');
  assert.equal(restored.lang, 'es');
  assert.deepEqual(restored.state, { node_id: 3 });
  assert.deepEqual(restored.currentPayload, payload);
});

test('Session exposes history, context, and timestamps from state', () => {
  const session = new Session({
    sessionId: 'session-state',
    state: {
      flow_id: 12,
      current_node: 4,
      context: { canal: 'web' },
      history: { edges: [1, 2], nodes: [1, 4] },
      created_at: 1700000000,
      updated_at: 1700000100,
      last_transition_at: 1700000050,
    },
    payload: null,
    transport: null,
    emitter: null,
    flowId: 'flow-state',
    lang: 'es',
  });

  assert.deepEqual(session.history, { edges: [1, 2], nodes: [1, 4] });
  assert.deepEqual(session.context, { canal: 'web' });
  assert.deepEqual(session.timestamps, {
    created_at: 1700000000,
    updated_at: 1700000100,
    last_transition_at: 1700000050,
  });
});

test('ExecKernelClient.startSession normalizes payload fields', async () => {
  const client = new ExecKernelClient({
    baseUrl: 'https://example.test',
    flowId: 'flow-start',
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      json: async () => ({
        session_id: 'session-start',
        state: { current_node: 7 },
        payload: {
          type: 'node',
          node_id: 7,
          title: 'Inicio',
          subtitle: 'Subtitulo',
          description: 'Descripcion',
          edges: [
            { edge_id: 42, to: 8, label: 'Continuar', extra: 'ignored' },
          ],
          extra_field: 'ignored',
        },
      }),
    }),
  });

  const session = await client.startSession();

  assert.deepEqual(session.currentPayload, {
    type: 'node',
    nodeId: 7,
    title: 'Inicio',
    subtitle: 'Subtitulo',
    description: 'Descripcion',
    edges: [{ id: 42, label: 'Continuar', to: 8 }],
  });
});

test('Session.selectEdge normalizes payload fields', async () => {
  const session = new Session({
    sessionId: 'session-select',
    state: { current_node: 1 },
    payload: { type: 'node', nodeId: 1, edges: [] },
    transport: {
      post: async (path) => {
        assert.equal(path, '/execkernel/session/next');
        return {
        session_id: 'session-select',
        state: { current_node: 2 },
        payload: {
          type: 'terminal',
          node_id: 2,
          outputs: [
            { type: 'url', url: 'https://example.test', label: 'Ir', extra: 'ignored' },
          ],
          extra: 'ignored',
        },
        };
      },
    },
    emitter: null,
    flowId: 'flow-select',
    lang: 'es',
  });

  const payload = await session.selectEdge(99);

  assert.deepEqual(payload, {
    type: 'terminal',
    nodeId: 2,
    outputs: [{ type: 'url', url: 'https://example.test', label: 'Ir' }],
  });
  assert.deepEqual(session.currentPayload, payload);
});

test('Session.start sets session data and emits events', async () => {
  const emitter = new EventEmitter();
  const events = [];
  let request = null;

  emitter.on('session:start', (session) => {
    events.push({ type: 'start', payload: session });
  });
  emitter.on('session:node', (payload) => {
    events.push({ type: 'node', payload });
  });

  const session = new Session({
    transport: {
      post: async (path, body) => {
        request = { path, body };
        return {
          session_id: 'session-started',
          state: { current_node: 5 },
          payload: {
            type: 'node',
            node_id: 5,
            edges: [{ edge_id: 1, to: 2, label: 'Continuar', extra: 'ignored' }],
          },
        };
      },
    },
    emitter,
    flowId: 'flow-start',
    lang: 'es',
  });

  const payload = await session.start({ origen: 'web' });

  assert.deepEqual(request, {
    path: '/execkernel/session/start',
    body: { flow: 'flow-start', context: { origen: 'web' }, lang: 'es' },
  });
  assert.equal(session.sessionId, 'session-started');
  assert.deepEqual(session.state, { current_node: 5 });
  assert.deepEqual(payload, {
    type: 'node',
    nodeId: 5,
    edges: [{ id: 1, label: 'Continuar', to: 2 }],
  });
  assert.deepEqual(session.currentPayload, payload);
  assert.equal(events[0].type, 'start');
  assert.equal(events[0].payload, session);
  assert.equal(events[1].type, 'node');
  assert.deepEqual(events[1].payload, payload);
});

test('ExecKernelClient.restoreSession restores local snapshots without HTTP', async () => {
  const client = new ExecKernelClient({
    baseUrl: 'https://example.test',
    flowId: 'flow-local',
    fetchImpl: () => {
      throw new Error('HTTP should not be called');
    },
  });

  const snapshot = {
    sessionId: 'session-local',
    state: { node_id: 10 },
    payload: {
      type: 'node',
      node_id: 10,
      edges: [{ edge_id: 99, to: 11, label: 'Siguiente', extra: 'ignored' }],
      extra: 'ignored',
    },
    flowId: 'flow-local',
    lang: 'es',
  };

  const session = await client.restoreSession(snapshot);

  assert.equal(session.sessionId, 'session-local');
  assert.equal(session.flowId, 'flow-local');
  assert.equal(session.lang, 'es');
  assert.deepEqual(session.state, { node_id: 10 });
  assert.deepEqual(session.currentPayload, {
    type: 'node',
    nodeId: 10,
    edges: [{ id: 99, label: 'Siguiente', to: 11 }],
  });
});

test('SDK preserves all three engine availability states and their reasons', async () => {
  const client = new ExecKernelClient({
    baseUrl: 'https://example.test',
    flowId: 'availability-flow',
    fetchImpl: async () => ({
      ok: true,
      status: 200,
      json: async () => ({
        session_id: 'availability-session',
        state: { graph_code: 'availability-flow', current_node: 20 },
        payload: {
          type: 'node', node_id: 20, title: 'Inicio',
          edges: [
            { id: 101, labels: [{ text: 'Continuar' }], enabled: true, availability: 'available', disabled_reason: null },
            { id: 407, labels: [{ text: 'Mayor de edad' }], enabled: false, availability: 'blocked', disabled_reason: 'context_value_failed' },
            { id: 408, labels: [{ text: 'Comprobar' }], enabled: true, availability: 'pending', disabled_reason: null },
          ],
        },
      }),
    }),
  });
  const session = await client.startSession();
  assert.deepEqual(session.currentPayload.edges, [
    { id: 101, label: 'Continuar', labels: [{ text: 'Continuar' }], enabled: true, availability: 'available', disabledReason: null },
    { id: 407, label: 'Mayor de edad', labels: [{ text: 'Mayor de edad' }], enabled: false, availability: 'blocked', disabledReason: 'context_value_failed' },
    { id: 408, label: 'Comprobar', labels: [{ text: 'Comprobar' }], enabled: true, availability: 'pending', disabledReason: null },
  ]);
  const snapshot = session.export();
  const restored = new Session({ state: {}, payload: null });
  restored.import(snapshot);
  assert.deepEqual(restored.currentPayload.edges, session.currentPayload.edges);
});

test('SDK preserves edge zero, negative nodes and all selected terminal output fields', async () => {
  const session = new Session({
    sessionId: 'signed-session',
    state: { graph_code: 'signed', current_node: -7 },
    payload: { type: 'node', nodeId: -7, edges: [{ id: 0, label: 'Continue' }] },
    transport: {
      post: async (path, body) => {
        assert.equal(path, '/execkernel/session/next');
        assert.equal(body.edge_id, 0);
        return {
          session_id: 'signed-session',
          state: { graph_code: 'signed', current_node: -9, history: { edges: [0], nodes: [-7, -9] } },
          payload: {
            type: 'terminal', node_id: -9,
            outputs: [
              { type: 'redirect', url: 'https://example.test/shared', label: null, lang: null, content: null, open_behavior: 'new_tab' },
              { type: 'content', url: null, label: null, lang: 'en', content: 'End', open_behavior: null },
              { type: 'content', url: null, label: 'Shared', lang: null, content: 'Common', open_behavior: null },
            ],
          },
        };
      },
    },
  });
  const result = await session.selectEdge(0);
  assert.equal(result.nodeId, -9);
  assert.deepEqual(result.outputs, [
    { type: 'redirect', url: 'https://example.test/shared', label: null, lang: null, content: null, openBehavior: 'new_tab' },
    { type: 'content', url: null, label: null, lang: 'en', content: 'End', openBehavior: null },
    { type: 'content', url: null, label: 'Shared', lang: null, content: 'Common', openBehavior: null },
  ]);
  const restored = new Session({ state: {}, payload: null });
  restored.import(session.export());
  assert.deepEqual(restored.currentPayload, result);
  assert.deepEqual(restored.history, { edges: [0], nodes: [-7, -9] });
});
