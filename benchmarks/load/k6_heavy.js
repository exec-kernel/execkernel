import { boundedInt, durationSeconds, runPath } from './common.js';
export const options = {
  stages: [
    { duration: durationSeconds('EXECKERNEL_WARMUP_SECONDS', 10), target: boundedInt('EXECKERNEL_TARGET_STEADY', 5, 100) },
    { duration: durationSeconds('EXECKERNEL_SPIKE_SECONDS', 20), target: boundedInt('EXECKERNEL_TARGET_SPIKE', 20, 100) },
    { duration: durationSeconds('EXECKERNEL_COOLDOWN_SECONDS', 10), target: 0 }
  ],
  thresholds: { checks: ['rate==1'], http_req_failed: ['rate==0'] }
};
export default runPath;
