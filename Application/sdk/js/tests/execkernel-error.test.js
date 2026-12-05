const test = require('node:test');
const assert = require('node:assert/strict');

const ExecKernelError = require('../src/ExecKernelError');

test('ExecKernelError.fromUnknown handles top-level error payloads', () => {
  const error = ExecKernelError.fromUnknown({
    ek_code: 'EK-TEST-001',
    type: 'TopLevelError',
    message: 'Top-level error',
    context: { node_id: 12 },
  });

  assert.equal(error.ekCode, 'EK-TEST-001');
  assert.equal(error.type, 'TopLevelError');
  assert.equal(error.message, 'Top-level error');
  assert.deepEqual(error.context, { node_id: 12 });
});

test('ExecKernelError.fromUnknown handles nested error payloads', () => {
  const error = ExecKernelError.fromUnknown({
    error: {
      ek_code: 'EK-TEST-002',
      type: 'NestedError',
      message: 'Nested error',
      context: { edge_id: 3 },
    },
  });

  assert.equal(error.ekCode, 'EK-TEST-002');
  assert.equal(error.type, 'NestedError');
  assert.equal(error.message, 'Nested error');
  assert.deepEqual(error.context, { edge_id: 3 });
});

test('Slim error envelope preserves canonical code, HTTP status and trace id', () => {
  const error = ExecKernelError.fromUnknown({
    error: { code: 'EK-INPUT-400', message: 'Invalid request', details: { http: 400, trace_id: 'trace-slim' } },
  });
  assert.equal(error.ekCode, 'EK-INPUT-400');
  assert.deepEqual(error.context, { http: 400, trace_id: 'trace-slim' });
});
