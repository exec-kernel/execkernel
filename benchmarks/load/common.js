import http from 'k6/http';
import { check, fail, sleep } from 'k6';
import { Counter } from 'k6/metrics';

const plan = JSON.parse(open('./scenarios.json'));
const base = __ENV.EXECKERNEL_BASE_URL || 'http://127.0.0.1:8080';
const scenario = __ENV.EXECKERNEL_SCENARIO || 'S1';
const runId = __ENV.EXECKERNEL_RUN_ID || '';
const mode = __ENV.EXECKERNEL_LOAD_MODE || 'root_step';
const completed = new Counter('ek_completed_paths');
const transitions = new Counter('ek_verified_transitions');

export function boundedInt(name, fallback, max) {
  const text = __ENV[name] || String(fallback);
  if (!/^[1-9][0-9]*$/.test(text) || !Number.isSafeInteger(Number(text)) || Number(text) > max) {
    throw new Error('Invalid ' + name);
  }
  return Number(text);
}

export function durationSeconds(name, fallback) {
  return String(boundedInt(name, fallback, 600)) + 's';
}

// The archived scenario controller is a benchmark-only target. Refuse
// accidental requests to production or an arbitrary remote deployment.
if (__ENV.EXECKERNEL_BENCH_ACK !== 'isolated'
    || !/^http:\/\/(?:127\.0\.0\.1|localhost):[0-9]{1,5}$/.test(base)
    || !/^[a-zA-Z0-9_-]{1,48}$/.test(runId)
    || plan.schema !== 'execkernel.load-plan.v1'
    || !Object.prototype.hasOwnProperty.call(plan.scenarios, scenario)
    || !['root_step', 'persisted_path'].includes(mode)
    || (scenario === 'S5' && mode !== 'persisted_path')) {
  throw new Error('Require isolated loopback target, unique EXECKERNEL_RUN_ID, valid scenario and load mode.');
}
const graph = plan.scenarios[scenario];
const steps = mode === 'persisted_path' ? graph.steps : graph.steps.slice(0, 1);
const maxIterations = boundedInt('EXECKERNEL_SESSIONS_PER_VU', 5, 100);

export function runPath() {
  if (__ITER >= maxIterations) { sleep(1); return; }
  const sid = runId + '-' + __VU + '-' + __ITER;
  const history = [];
  for (const step of steps) {
    history.push(step.edge_id);
    const res = http.post(base + '/execkernel/next', JSON.stringify({
      scenario, session: sid, edge: step.edge_id, lang: 'es',
      persist: mode === 'persisted_path', timestamp: step.timestamp
    }), { headers: { 'Content-Type': 'application/json' }, timeout: '5s', redirects: 0 });
    let body;
    try { body = res.json(); } catch (_) { body = null; }
    const valid = check(res, {
      'verified scenario step': (r) => r.status === 200 && body && body.session && body.payload
        && body.session.graph_code === graph.graph_code
        && body.session.current_node === step.to && body.payload.type === step.type
        && body.session.history && JSON.stringify(body.session.history.edges) === JSON.stringify(history)
    });
    if (!valid) { fail('Invalid scenario response; stop this path'); }
    transitions.add(1);
  }
  completed.add(1); // root-step path is not a completed business session.
  sleep(0.1);
}

export const maxSessionsPerVU = maxIterations;
