---
title: "Inicio rápido con JavaScript y TypeScript"
description: "Utiliza el SDK JavaScript para iniciar una sesión remota, preparar la vista de una aplicación y elegir una transición, con una variante tipada en TypeScript."
---

El SDK JavaScript permite que una aplicación JavaScript o TypeScript se comunique con la API HTTP de ExecKernel. El grafo se ejecuta en el servicio; el SDK proporciona una interfaz asíncrona para iniciar una sesión, elegir una arista y recuperar la sesión más adelante.

Aprenderás a utilizar esas operaciones desde un backend Node.js y a preparar los resultados para la interfaz de tu aplicación. Una aplicación de navegador puede enviar las elecciones del usuario a ese backend, que conserva el token del servicio fuera del código público del navegador.

Retomaremos el grafo de ejemplo de [Tu primer grafo](first-graph.md), en el que se puede elegir recogida en tienda o entrega a domicilio. Esta última solo estará disponible si hay cobertura. Utilizaremos sus dos opciones y su resultado final para construir los datos de un formulario de selección y una confirmación, primero en JavaScript y después con los tipos de TypeScript.

## Preparar el servicio y el SDK

Utiliza un entorno Node.js con `fetch` integrado, como Node.js 22, y el [paquete `@execkernel/sdk` instalado](installation.md). También necesitas una API en ejecución con el grafo `delivery-options` presentado en [Tu primer grafo](first-graph.md). El [Inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) prepara ese servicio y el grafo.

Los ejemplos utilizan las variables de entorno `EXECKERNEL_BASE_URL` y `EXECKERNEL_API_TOKEN` que se preparan en el inicio rápido de la API. Para un servicio existente, asígnales su URL y su token de acceso. La URL base corresponde a la raíz del servicio, por ejemplo `http://127.0.0.1:4320`; el SDK añade la ruta de cada operación.

## Crear un cliente para el grafo

`ExecKernelClient` reúne la configuración de conexión y el identificador del grafo. En el SDK, ese identificador se llama `flowId`: para este ejemplo es la cadena `delivery-options`, no el identificador numérico de un nodo o una sesión.

```javascript
const { ExecKernelClient } = require('@execkernel/sdk');

const baseUrl = process.env.EXECKERNEL_BASE_URL;
const apiKey = process.env.EXECKERNEL_API_TOKEN;

if (!baseUrl || !apiKey) {
  throw new Error('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
}

const client = new ExecKernelClient({
  baseUrl,
  apiKey,
  flowId: 'delivery-options',
  lang: 'es',
});
```

`apiKey` contiene el token Bearer del servicio. `lang` selecciona las etiquetas, los títulos y el contenido del grafo. Crear este cliente todavía no inicia ninguna ejecución; un mismo cliente puede crear sesiones individuales cuando las necesite la aplicación.

Los ejemplos JavaScript utilizan CommonJS. El archivo completo tiene la extensión `.cjs` para ejecutarse con ese formato de módulos aunque el proyecto que lo contiene utilice módulos ES.

## Iniciar la ejecución y construir una vista

Las siguientes operaciones se sitúan dentro de una función asíncrona. `startSession()` envía el contexto inicial y devuelve un objeto `Session` que representa la nueva ejecución.

```javascript
const session = await client.startSession({
  delivery_available: true,
});
```

En este caso, la aplicación ya ha comprobado que puede realizar la entrega en la dirección del cliente. ExecKernel utiliza ese dato para evaluar la condición del grafo; no comprueba la dirección por su cuenta.

La propiedad `currentPayload` de la sesión describe lo que puede mostrar la aplicación. Los datos del estado y del payload son de solo lectura; los métodos de la sesión realizan las operaciones que los actualizan. En el nodo inicial, su `type` es `'node'` y su array `edges` contiene las opciones de salida. Podemos transformar ese payload en un encabezado y los datos de los botones:

```javascript
const payload = session.currentPayload;
if (!payload || payload.type !== 'node') {
  throw new Error('Expected delivery choices.');
}

const view = {
  heading: payload.title,
  choices: payload.edges.map(edge => ({
    edgeId: edge.id,
    label: edge.label,
    enabled: edge.enabled !== false,
  })),
};
```

Este objeto de vista pertenece a la aplicación. Una plantilla o un componente del frontend puede utilizar su encabezado, «¿Cómo quieres recibir tu pedido?», y mostrar estas opciones:

| Etiqueta | Arista que se envía | Habilitada |
| --- | --- | --- |
| Recoger en tienda | `10` | Sí |
| Entrega a domicilio | `20` | Sí |

El SDK ofrece la etiqueta seleccionada en `edge.label`, por lo que la aplicación no necesita extraerla del array de etiquetas de la respuesta HTTP. El identificador de la arista relaciona la opción visible con la transición que recibirá el servicio.

## Elegir una arista y mostrar el resultado

La elección enviada por el cliente se convierte en una llamada a `selectEdge()` sobre la sesión. En este ejemplo, la arista `20` conduce a la entrega a domicilio.

```javascript
const result = await session.selectEdge(20);
```

El método envía la elección a la API. Cuando recibe una respuesta válida, actualiza el mismo objeto `Session` y devuelve su nuevo payload. Por tanto, `result` y `session.currentPayload` describen ahora el terminal de entrega a domicilio. Espera a que termine cada operación antes de enviar otra selección para la misma sesión.

Un payload terminal tiene `type: 'terminal'` y un array `outputs`. En este grafo, una salida de contenido proporciona el mensaje de confirmación:

```javascript
if (result.type === 'terminal') {
  const confirmation = {
    heading: result.title,
    messages: result.outputs
      .filter(output => output.type === 'content')
      .map(output => output.content),
  };
}
```

El encabezado es «Entrega a domicilio seleccionada» y el mensaje es «Confirma la dirección de entrega de tu pedido». Tu aplicación puede mostrar ese resultado y continuar con la gestión del pedido. El SDK ha completado la transición del grafo; crear un envío sigue siendo una operación de la aplicación.

Las opciones visibles orientan al cliente, pero el servicio sigue validando la arista elegida. Si inicias otra sesión con `delivery_available` a `false`, la entrega a domicilio no estará disponible.

## Recuperar la sesión en otra petición

Guarda el identificador de sesión devuelto junto al registro de la aplicación al que pertenece esta ejecución. Una petición posterior al backend puede crear un cliente con la misma configuración de conexión y recuperar la sesión por ese identificador:

```javascript
const sessionId = session.sessionId;
if (!sessionId) throw new Error('Missing session identifier.');

const resumed = await client.restoreSession(sessionId);
```

Pasar el identificador a `restoreSession()` provoca una petición a la API. Después de la selección anterior, `resumed.currentPayload` describe el nodo 3 y el resultado de entrega. La sesión debe seguir guardada en la API y encontrarse dentro de su periodo de conservación.

Cuando falla una operación del SDK, la promesa se rechaza con un `ExecKernelError` que contiene un `ekCode` y un mensaje. El ejemplo completo muestra ese código. Perder una respuesta no permite saber si la elección remota llegó a completarse; recupera la sesión guardada antes de decidir si debes solicitar otra transición.

## Ejecutar el ejemplo JavaScript

El [ejemplo JavaScript completo](../../examples/getting-started/remote-delivery.cjs) contiene una función `deliveryView()` para los dos tipos de payload y las operaciones que acabamos de explicar. Guárdalo como `remote-delivery.cjs` en tu proyecto, con `@execkernel/sdk` instalado y las variables de conexión definidas.

```bash
EXECKERNEL_LANG=es node remote-delivery.cjs
```

Muestra las opciones, la confirmación, el identificador de sesión y `resumedNode: 3`. Son los datos que recibiría la capa de presentación de tu aplicación. El ejemplo elige automáticamente la arista `20`; en un controlador real, la arista procede de la selección del cliente.

<details>
<summary>Programa JavaScript completo</summary>

```javascript
'use strict';

const { ExecKernelClient, ExecKernelError } = require('@execkernel/sdk');

function deliveryView(payload) {
  if (!payload) throw new Error('The service did not return a displayable payload.');

  if (payload.type === 'node') {
    return {
      heading: payload.title ?? '',
      choices: payload.edges.map(edge => ({
        edgeId: edge.id,
        label: edge.label ?? String(edge.id),
        enabled: edge.enabled !== false,
      })),
    };
  }

  return {
    heading: payload.title ?? '',
    messages: payload.outputs
      .filter(output => output.type === 'content' && typeof output.content === 'string')
      .map(output => output.content),
  };
}

async function main() {
  const baseUrl = process.env.EXECKERNEL_BASE_URL;
  const apiKey = process.env.EXECKERNEL_API_TOKEN;
  const lang = process.env.EXECKERNEL_LANG || 'en';

  if (!baseUrl || !apiKey) {
    throw new Error('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
  }

  const client = new ExecKernelClient({
    baseUrl,
    apiKey,
    flowId: 'delivery-options',
    lang,
  });

  const session = await client.startSession({ delivery_available: true });
  const sessionId = session.sessionId;
  if (!sessionId) throw new Error('The service did not return a session identifier.');
  const choices = deliveryView(session.currentPayload);

  const payload = await session.selectEdge(20);
  const confirmation = deliveryView(payload);

  const resumed = await client.restoreSession(sessionId);

  console.log(JSON.stringify({
    sessionId,
    choices,
    confirmation,
    resumedNode: resumed.currentPayload?.nodeId,
  }, null, 2));
}

main().catch(error => {
  console.error(error instanceof ExecKernelError
    ? error.ekCode + ': ' + error.message
    : error.message);
  process.exitCode = 1;
});
```

</details>

## Utilizar las mismas operaciones en TypeScript

El SDK incluye sus declaraciones TypeScript. Las operaciones asíncronas son las mismas; la diferencia útil es que el compilador puede distinguir un payload de nodo, que tiene `edges`, de un payload terminal, que tiene `outputs`.

Por ejemplo, la función que construye la vista puede aceptar `DeepReadonly<Payload> | null`. `Payload` es la unión de los dos tipos de payload del SDK, mientras que `DeepReadonly` refleja que los datos expuestos por una sesión son de solo lectura. La función crea los objetos de vista de la aplicación sin modificar el payload del SDK.

```typescript
import type { DeepReadonly, Payload } from '@execkernel/sdk';

function deliveryView(payload: DeepReadonly<Payload> | null) {
  if (!payload) throw new Error('The service did not return a displayable payload.');

  if (payload.type === 'node') {
    return {
      heading: payload.title ?? '',
      choices: payload.edges.map(edge => ({
        edgeId: edge.id,
        label: edge.label ?? String(edge.id),
        enabled: edge.enabled !== false,
      })),
    };
  }

  return {
    heading: payload.title ?? '',
    messages: payload.outputs.flatMap(output =>
      output.type === 'content' && typeof output.content === 'string'
        ? [output.content]
        : []),
  };
}
```

Después de comprobar `payload.type === 'node'`, TypeScript permite acceder a `edges`. En la otra rama sabe que el payload es terminal y permite utilizar `outputs`. Así quedan explícitos los dos caminos de presentación, sin forzar un tipo de payload sobre el otro mediante una aserción.

La [versión TypeScript completa](../../examples/getting-started/remote-delivery.cts) añade estos tipos al mismo ejemplo ejecutable. Utilízala en lugar del archivo JavaScript si prefieres seguir este recorrido con TypeScript. Guárdala como `remote-delivery.cts` en tu proyecto. Si todavía no tienes herramientas de TypeScript configuradas, instala el compilador y las declaraciones del entorno Node.js:

```bash
npm install --save-dev typescript @types/node
```

`@types/node` describe funciones del entorno Node.js como `process.env`; las declaraciones de ExecKernel ya vienen con el SDK. Compila el ejemplo y ejecuta el archivo generado:

```bash
npx tsc remote-delivery.cts --strict --target ES2022 --module NodeNext --moduleResolution NodeNext --lib ES2022,DOM --outDir build
EXECKERNEL_LANG=es node build/remote-delivery.cjs
```

La extensión `.cts` produce un archivo CommonJS con extensión `.cjs`. Obtendrás las mismas dos vistas y recuperarás el mismo nodo que en JavaScript. Si tu aplicación ya utiliza TypeScript, integra el ejemplo en su configuración de módulos y su proceso de compilación habituales.

Para ver una interfaz completa construida alrededor de la ejecución remota, abre el [Asistente de reservas](https://showcase.execkernel.org/booking/) del Showcase. Elige un servicio y una cita, y observa cómo las opciones disponibles guían la interfaz de un paso al siguiente.
