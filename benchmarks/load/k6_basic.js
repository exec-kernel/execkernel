import { boundedInt, maxSessionsPerVU, runPath } from './common.js';
export const options = {
  scenarios: {
    basic: {
      executor: 'per-vu-iterations',
      vus: boundedInt('EXECKERNEL_VUS', 5, 100),
      iterations: maxSessionsPerVU,
      maxDuration: '10m'
    }
  },
  thresholds: { checks: ['rate==1'], http_req_failed: ['rate==0'] }
};
export default runPath;
