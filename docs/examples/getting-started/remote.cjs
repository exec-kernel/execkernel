const { ExecKernelClient, ExecKernelError } = require('@execkernel/sdk');

async function main() {
  const client = new ExecKernelClient({
    baseUrl: process.env.EXECKERNEL_BASE_URL,
    apiKey: process.env.EXECKERNEL_API_TOKEN,
    flowId: 'delivery-options',
    lang: 'en',
  });

  const session = await client.startSession({ delivery_available: true });
  console.log(session.currentPayload.title);

  const result = await session.selectEdge(20);
  console.log(result.title);

  const resumed = await client.restoreSession(session.sessionId);
  console.log('Resumed at node', resumed.currentPayload.nodeId);
}

main().catch(error => {
  console.error(error instanceof ExecKernelError ? `${error.ekCode}: ${error.message}` : error);
  process.exitCode = 1;
});
