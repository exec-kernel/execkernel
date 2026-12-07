<img src="https://execkernel.org/favicon.svg" alt="ExecKernel logo" width="64" height="64">

# ExecKernel JavaScript and TypeScript SDK

**Drive graph-based workflows from your JavaScript or TypeScript backend.**

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Interactive showcase](https://showcase.execkernel.org/) · [Español](https://github.com/exec-kernel/execkernel/blob/main/Application/sdk/js/README.es.md)

The SDK is an HTTP client for the [ExecKernel](https://github.com/exec-kernel/execkernel) execution engine. Your application starts sessions, displays available choices and requests transitions. The engine runs on a separate service, which evaluates rules and persists sessions.

## Installation

```bash
npm install @execkernel/sdk
```

The package uses CommonJS, includes TypeScript declarations and has no runtime npm dependencies. Use a runtime with native `fetch`, such as Node.js 22, or supply a compatible implementation through `fetchImpl`.

## Quick start

Start the service and mount the delivery graph from the [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/). Export the service URL and token as described there. Run the SDK on your backend, not in a public browser bundle containing that token.

Save this as `remote.cjs` in your application:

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

Run it:

```bash
node remote.cjs
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

The session holds the confirmed state and payload. `selectEdge()` requests a transition and updates the same Session object after a valid response. `restoreSession(sessionId)` retrieves the server state again.

## TypeScript

The package exports its types. For example, save this as `describe.cts` to turn a payload into text for your application:

```typescript
import type { DeepReadonly, Payload } from '@execkernel/sdk';

export function describe(payload: DeepReadonly<Payload>): string[] {
  return payload.type === 'node'
    ? payload.edges.map(edge => edge.label ?? String(edge.id))
    : payload.outputs.flatMap(o => typeof o.content === 'string' ? [o.content] : []);
}
```

Checking `type` narrows the union to a node or terminal payload. Compile with your project's TypeScript configuration (with fetch types available).

## Session operations

| Operation | Purpose |
| --- | --- |
| `client.startSession(context)` | Start a new execution. |
| `session.selectEdge(edgeId, context)` | Request a transition and update confirmed state. |
| `client.restoreSession(sessionId)` | Resume a server-side session by ID. |
| `client.inspect()` | Inspect graph structure. |
| `client.status(sessionId)` | Read current session status. |
| `client.destroy(sessionId)` | Delete a session. |

The SDK also provides context and edge-choice builders, payload type guards, events and local snapshot import/export. Importing a local snapshot does not resume or rewind the server-side session.

HTTP context values must be strings, booleans or finite numbers, with string keys. Handle `ExecKernelError` using its `ekCode` and resume a known session before retrying after an ambiguous connection failure. Your backend controls user authorization, trusted inputs and external business effects.

## Documentation

[JavaScript and TypeScript quick start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) · [SDK reference](https://docs.execkernel.org/reference/javascript-sdk/) · [HTTP API reference](https://docs.execkernel.org/reference/http-api-endpoints/) · [API deployment](https://docs.execkernel.org/production/deploying-the-api/)

ExecKernel is in public development (0.x). Minor releases may introduce deliberate breaking changes; keep dependencies within the minor series you have tested and commit your lock file.

[npm package](https://www.npmjs.com/package/@execkernel/sdk) · [Source repository](https://github.com/exec-kernel/execkernel) · [MIT License](LICENSE) · [Issues](https://github.com/exec-kernel/execkernel/issues)
