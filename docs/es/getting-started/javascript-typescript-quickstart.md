---
title: "Inicio rápido con JavaScript y TypeScript"
description: "Llama a una API de ExecKernel en ejecución desde Node.js."
---

El SDK JavaScript permite a un backend Node.js controlar sesiones a través de la API HTTP. El grafo y las reglas permanecen en el servicio, y tu código recibe objetos sencillos listos para mostrar en la interfaz.

Ejecutaremos el ejemplo de entrega de [Tu primer grafo](first-graph.md) utilizando el servicio y las variables de entorno del [inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/). Necesitas Node.js 22 y el [SDK](installation.md) instalado en tu proyecto. Ejecuta este código en un servidor, ya que el token del servicio nunca debe llegar al navegador.

## Escribir el script

Guarda lo siguiente como [`remote.cjs`](https://docs.execkernel.org/examples/getting-started/remote.cjs):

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

El cliente contiene la configuración de la conexión y el grafo que se debe utilizar (`flowId`). `startSession()` devuelve un objeto de sesión cuyo `currentPayload` describe el paso actual. `selectEdge()` envía una elección y actualiza ese mismo objeto, y `restoreSession()` lo recupera de nuevo por su identificador.

## Ejecutar el script

```bash
node remote.cjs
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

## TypeScript

El paquete incluye sus tipos. Un payload puede corresponder a un nodo, con `edges`, o a un terminal, con `outputs`. Comprobar `type` permite al compilador saber cuál de los dos tienes. Por ejemplo, [`describe.cts`](https://docs.execkernel.org/examples/getting-started/describe.cts) convierte el payload en texto que puedes mostrar:

```typescript
import type { DeepReadonly, Payload } from '@execkernel/sdk';

export function describe(payload: DeepReadonly<Payload>): string[] {
  return payload.type === 'node'
    ? payload.edges.map(edge => edge.label ?? String(edge.id))
    : payload.outputs.flatMap(o => typeof o.content === 'string' ? [o.content] : []);
}
```
