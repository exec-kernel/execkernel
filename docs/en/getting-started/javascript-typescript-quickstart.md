---
title: "JavaScript and TypeScript quick start"
description: "Call a running ExecKernel API from Node.js."
---

The JavaScript SDK lets a Node.js backend drive sessions on the HTTP API. The graph and the rules stay on the service, and your code receives plain objects ready to render.

We'll run the delivery example from [Your first graph](first-graph.md) using the service and environment variables from the [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/). You need Node.js 22 and the [SDK](installation.md) installed in your project. Run this on a server, since the service token must never reach the browser.

## Write the script

Save this as [`remote.cjs`](https://docs.execkernel.org/examples/getting-started/remote.cjs):

```javascript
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
```

The client holds the connection and the graph to use (`flowId`). `startSession()` returns a session object whose `currentPayload` describes the current step. `selectEdge()` sends a choice and updates that same object, and `restoreSession()` fetches it again by ID.

## Run it

```bash
node remote.cjs
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

## TypeScript

The package ships its types. A payload is either a node, with `edges`, or a terminal, with `outputs`, and checking `type` lets the compiler know which one you have. For example, [`describe.cts`](https://docs.execkernel.org/examples/getting-started/describe.cts) turns the payload into text you can present:

```typescript
import type { DeepReadonly, Payload } from '@execkernel/sdk';

export function describe(payload: DeepReadonly<Payload>): string[] {
  return payload.type === 'node'
    ? payload.edges.map(edge => edge.label ?? String(edge.id))
    : payload.outputs.flatMap(o => typeof o.content === 'string' ? [o.content] : []);
}
```
