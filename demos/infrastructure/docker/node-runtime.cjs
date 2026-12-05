'use strict';
// One Fastify runtime, independently compiled app plugins and dependency trees.
const Fastify = require('/app/technical-support/node_modules/fastify');
const registrations = [
  require('/app/technical-support/build/server.js').register,
  require('/app/booking-assistant/build/server.js').register,
  require('/app/webhook-lab/receive.cjs').register
];

async function main() {
  process.umask(0o077);
  const app = Fastify({logger:false,trustProxy:false,bodyLimit:65536,requestTimeout:10000});
  for (const register of registrations) app.register(register);
  await app.listen({host:'0.0.0.0',port:8080});
}
main().catch(() => {
  console.error('Showcase Node runtime startup failed');
  process.exitCode = 1;
});
