<img src="https://execkernel.org/favicon.svg" alt="Logo de ExecKernel" width="64" height="64">

# SDK JavaScript y TypeScript de ExecKernel

**Controla flujos basados en grafos desde tu backend JavaScript o TypeScript.**

[Web](https://execkernel.org/es/) · [Documentación](https://docs.execkernel.org/es/) · [Showcase interactivo](https://showcase.execkernel.org/?lang=es) · [English](https://github.com/exec-kernel/execkernel/blob/main/Application/sdk/js/README.md)

El SDK es un cliente HTTP del motor de ejecución [ExecKernel](https://github.com/exec-kernel/execkernel). Tu aplicación inicia sesiones, muestra las opciones disponibles y solicita transiciones. El motor se ejecuta en un servicio independiente que evalúa las reglas y conserva las sesiones.

## Instalación

```bash
npm install @execkernel/sdk
```

El paquete utiliza CommonJS, incluye declaraciones TypeScript y no tiene dependencias npm de runtime. Utiliza un entorno con `fetch` nativo, como Node.js 22, o proporciona una implementación compatible mediante `fetchImpl`.

## Inicio rápido

Arranca el servicio y monta el grafo de entrega del [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/). Exporta la URL y el token tal como se explica allí. Ejecuta el SDK en tu backend, no en código público de navegador que contenga ese token.

Guarda este código como `remote.cjs` en tu aplicación:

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

Ejecútalo:

```bash
node remote.cjs
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

La sesión conserva el estado y el payload confirmados. `selectEdge()` solicita una transición y actualiza el mismo objeto Session tras una respuesta válida. `restoreSession(sessionId)` vuelve a recuperar el estado del servidor. El grafo de este tutorial contiene textos en inglés.

## TypeScript

El paquete exporta sus tipos. Por ejemplo, guarda este código como `describe.cts` para convertir un payload en texto que puedas presentar en tu aplicación:

```typescript
import type { DeepReadonly, Payload } from '@execkernel/sdk';

export function describe(payload: DeepReadonly<Payload>): string[] {
  return payload.type === 'node'
    ? payload.edges.map(edge => edge.label ?? String(edge.id))
    : payload.outputs.flatMap(o => typeof o.content === 'string' ? [o.content] : []);
}
```

Al comprobar `type`, TypeScript distingue entre un payload de nodo y uno terminal. Compila con la configuración TypeScript de tu proyecto (con los tipos de fetch disponibles).

## Operaciones de sesión

| Operación | Función |
| --- | --- |
| `client.startSession(context)` | Inicia una ejecución nueva. |
| `session.selectEdge(edgeId, context)` | Solicita una transición y actualiza el estado confirmado. |
| `client.restoreSession(sessionId)` | Recupera una sesión del servidor por su ID. |
| `client.inspect()` | Inspecciona la estructura del grafo. |
| `client.status(sessionId)` | Consulta el estado actual de una sesión. |
| `client.destroy(sessionId)` | Elimina una sesión. |

El SDK también ofrece constructores de contexto y elecciones, comprobaciones de tipo de payload, eventos e importación y exportación de snapshots locales. Importar un snapshot local no recupera ni rebobina la sesión del servidor.

El contexto HTTP debe contener claves de texto y valores de tipo cadena, booleano o número finito. Gestiona `ExecKernelError` utilizando su propiedad `ekCode` y recupera una sesión conocida antes de repetir una operación tras un fallo de conexión con resultado incierto. Tu backend controla la autorización de usuarios, las entradas fiables y los efectos externos de negocio.

## Documentación

[Inicio rápido de JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/) · [Referencia del SDK](https://docs.execkernel.org/es/reference/javascript-sdk/) · [Referencia de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) · [Despliegue de la API](https://docs.execkernel.org/es/production/deploying-the-api/)

ExecKernel está en desarrollo público (0.x). Las versiones minor pueden introducir cambios incompatibles deliberados; mantén las dependencias dentro de la serie minor que hayas probado y conserva el archivo de bloqueo en tu repositorio.

[Paquete npm](https://www.npmjs.com/package/@execkernel/sdk) · [Repositorio de código](https://github.com/exec-kernel/execkernel) · [Licencia MIT](LICENSE) · [Issues](https://github.com/exec-kernel/execkernel/issues)
