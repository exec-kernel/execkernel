---
title: "SDK de JavaScript y TypeScript"
description: "Conecta las operaciones asíncronas de sesión con las opciones, los resultados y la recuperación de tu aplicación mediante el SDK de JavaScript y sus tipos de TypeScript."
---

El SDK de JavaScript conecta tu aplicación con la API HTTP de ExecKernel. La API ejecuta el grafo y conserva la sesión; el SDK ofrece operaciones asíncronas y un objeto `Session` con el último estado y payload que ha recibido. Tu aplicación convierte ese payload en controles, mensajes y la siguiente pantalla.

Esta guía desarrolla esa conexión: dónde situar el cliente, cómo una elección cambia la vista y qué hacer cuando la API la rechaza. Parte de una aplicación existente, el [SDK instalado](https://docs.execkernel.org/es/getting-started/installation/) y una API accesible. La [guía de inicio de JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/) explica la primera conexión.

## Sitúa el acceso a la API en tu aplicación

En una aplicación web con un token Bearer de servicio, crea el cliente del SDK en tu backend de Node.js. El navegador envía la elección a tu aplicación; tu backend comprueba qué sesión pertenece a esa persona, obtiene el contexto que necesita el grafo y llama a ExecKernel. Puede devolver un modelo de vista: un objeto con los datos que necesita la interfaz.

Así, la credencial del servicio permanece en la configuración del servidor. Utilizar JavaScript no exige incluirla en el código público del navegador. El SDK es un cliente HTTP: no ejecuta el motor PHP localmente en el navegador ni en Node.js.

Un grafo puede describir cualquiera de los procesos admitidos. Para concretar la integración, retomamos `learning-path` de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` ofrece una guía mediante la arista `101` y práctica en el navegador mediante la `102`. La guía termina en el terminal `20`; la práctica termina en el `30` y requiere `practiceEnabled: true` en el contexto. La API debe tener ese grafo disponible; [Integración con la API HTTP](https://docs.execkernel.org/es/integration/http-api/) explica la parte de la API.

```javascript
const { ExecKernelClient } = require('@execkernel/sdk');

const client = new ExecKernelClient({
  baseUrl: process.env.EXECKERNEL_BASE_URL,
  apiKey: process.env.EXECKERNEL_API_TOKEN,
  flowId: 'learning-path',
  lang: 'es',
});
```

`baseUrl` es la URL raíz del servicio; el SDK añade las rutas de sus endpoints. `apiKey` proporciona el token Bearer. `flowId` identifica el grafo, mientras que `lang` selecciona el idioma de presentación. Crear el cliente no crea una sesión. El programa completo de esta página comprueba las variables de entorno necesarias antes de construirlo.

## Inicia una sesión y prepara las opciones

El inicio devuelve una `Session` cuando la API ha respondido. Aquí, tu aplicación ha determinado que la práctica no está disponible:

```javascript
const session = await client.startSession({ practiceEnabled: false });
const sessionId = session.sessionId;
if (!sessionId) throw new Error('Missing session identifier.');
```

Guarda `sessionId` junto al registro de tu aplicación al que pertenece esta ejecución. Ese identificador permite recuperar la sesión remota en peticiones posteriores. El objeto `Session` es la representación local que el SDK mantiene de esa ejecución.

Su `currentPayload` contiene los datos de presentación. Para un nodo ordinario, el SDK expone `type: 'node'`, un `nodeId` y un array `edges`. La siguiente transformación prepara los datos de una pantalla de selección:

```javascript
const { isNodePayload } = require('@execkernel/sdk');

const payload = session.currentPayload;
if (!isNodePayload(payload)) throw new Error('Expected choices.');

const view = {
  kind: 'choices',
  heading: payload.title ?? '',
  choices: payload.edges.map(edge => ({
    edgeId: edge.id,
    label: edge.label ?? String(edge.id),
    enabled: edge.enabled !== false,
    availability: edge.availability ?? null,
    reason: edge.disabledReason ?? null,
  })),
};
```

`isNodePayload()` comprueba que el valor tenga la estructura de un payload de nodo. El SDK ya ha normalizado los campos de presentación recibidos por HTTP: `edge.label` contiene la etiqueta seleccionada y `disabledReason` utiliza el nombre de campo de JavaScript. Tu aplicación crea sus propios objetos sin modificar los datos de solo lectura de la sesión.

Con este grafo y contexto, el título es «¿Cómo quieres aprender?». «Leer la guía» está disponible; «Practicar en el navegador» aparece deshabilitada, con `availability: 'blocked'` y el motivo `context_value_failed`. Tu interfaz puede desactivar el segundo control y convertir ese motivo en un texto adecuado.

La disponibilidad describe la opción que se presenta. Con las políticas que exponen `pending`, un control habilitado puede tener aún una validación pendiente al seleccionarlo. Conserva esa distinción en tu modelo de vista cuando sea relevante; la API decide cuando recibe la elección.

## Espera la respuesta y sustituye la vista

La interfaz envía el identificador entero de una arista. En la petición a tu backend, obtén ese ID del control seleccionado, comprueba la petición y utiliza la sesión asociada al registro autenticado de tu aplicación. La selección de la guía queda así:

```javascript
const result = await session.selectEdge(101);
```

El método envía la elección a la API. Tras una respuesta correcta y válida, sustituye el estado y el payload locales de la sesión y devuelve el nuevo payload. `result` y `session.currentPayload` describen entonces el mismo resultado.

El segundo argumento, opcional, aporta cambios de contexto. Esos valores deben proceder de datos comprobados por tu backend. Por ejemplo, enviar `{ practiceEnabled: true }` cambia una entrada de la condición; no es un permiso que deba concederse un campo del navegador sin verificar. [Builders, payloads y snapshots de sesión](https://docs.execkernel.org/es/integration/builders-payloads-snapshots/) explica las formas de entrada admitidas.

Mientras la promesa esté pendiente, tu interfaz debe indicar que se está enviando la elección e impedir otro envío para esa sesión. Espera las operaciones por orden. El SDK rechaza las operaciones solapadas sobre una misma sesión a través de su cliente; esa protección no coordina clientes distintos ni procesos diferentes de tu aplicación.

La respuesta de la guía es terminal. Un payload terminal contiene `outputs` en lugar de más `edges`:

```javascript
const { isTerminalPayload } = require('@execkernel/sdk');

if (isTerminalPayload(result)) {
  const view = {
    kind: 'result',
    heading: result.title ?? '',
    messages: result.outputs.flatMap(output =>
      output.type === 'content' && typeof output.content === 'string'
        ? [output.content] : []),
    links: result.outputs.flatMap(output =>
      (output.type === 'url' || output.type === 'redirect')
        && typeof output.url === 'string'
        ? [{ kind: output.type, label: output.label ?? output.url, url: output.url }]
        : []),
  };
}
```

Tu aplicación puede sustituir el formulario por «Guía seleccionada», el mensaje «Lee la guía a tu ritmo.» y un enlace «Abrir la guía». Un output `redirect` también entrega datos para que tu aplicación actúe; el SDK no navega por el navegador. Aplica las reglas de tu aplicación sobre destinos al presentar enlaces o navegar. Las URLs de `example.org` del grafo son destinos ilustrativos.

## Haz comprensible una elección rechazada

La API puede rechazar una elección aunque la petición le haya llegado correctamente. En la API independiente, enviar la arista de práctica bloqueada de este ejemplo devuelve HTTP `403` con el código `EK-SEC-NAV-002`. El SDK rechaza la promesa con un `ExecKernelError`.

El servicio de aplicación del ejemplo completo trata ese caso conocido recuperando el payload actual y devolviendo un resultado rechazado con la vista actualizada. Este es su método `choose()`; `this.session` y `this.client` son campos del código de tu aplicación:

```javascript
async choose(edgeId, context = {}) {
  if (!this.session || !this.sessionId) throw new Error('Start or resume first.');
  try {
    await this.session.selectEdge(edgeId, context);
    return { accepted: true, view: this.view };
  } catch (error) {
    if (!(error instanceof ExecKernelError) || error.ekCode !== 'EK-SEC-NAV-002') {
      throw error;
    }
    const view = await this.resume(this.sessionId);
    return { accepted: false, code: error.ekCode, view };
  }
}
```

La interfaz puede explicar que la elección no está disponible y seguir mostrando las opciones del nodo `10`. Debe emplear sus propios textos para el código recibido. El servicio no repite la selección rechazada.

Este tratamiento corresponde a un rechazo conocido de la API. Una conexión perdida o una respuesta inválida plantean otra pregunta: ¿llegó la API a aplicar la operación? El SDK conserva la última representación local aceptada, pero eso no demuestra la posición del backend. Utiliza `client.status(sessionId)` para consultarla y recupera su payload cuando corresponda antes de decidir otro cambio. [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) desarrolla esa recuperación. El transporte de JavaScript no incorpora un bucle de reintentos ni un plazo máximo de petición.

![Vistas ilustrativas de una aplicación: el nodo 10 ofrece la guía y la práctica deshabilitada; durante el envío se desactivan los controles; un rechazo conserva las opciones y una selección válida de la guía muestra el terminal 20 con un mensaje y un enlace.](../../assets/integration/cards-07/js-interface-es.svg)

La figura ilustra vistas que tu aplicación puede construir con los datos recibidos; no es una interfaz incorporada en el SDK. El rechazo y la aceptación son resultados alternativos de un envío.

## Recupera la sesión en otra petición

Una petición posterior a tu backend puede construir un cliente con la misma configuración de API y pasar el ID guardado a `restoreSession()`:

```javascript
const resumed = await client.restoreSession(sessionId);
const currentView = toView(resumed.currentPayload);
```

`toView()` es la función de transformación de tu aplicación incluida en el ejemplo completo. Después de elegir la guía, `currentView` describe el terminal `20`. La API debe conservar todavía la sesión y permitir su reanudación.

Pasar un ID provoca una petición a la API. Pasar, en cambio, un snapshot guardado que contenga `state` o `payload` reconstruye una representación local sin esa petición. Son dos usos distintos del mismo método; [Snapshots de sesión](https://docs.execkernel.org/es/integration/builders-payloads-snapshots/) explica cuándo resulta útil cada uno.

La clase `SessionService` del ejemplo conserva una única `Session` local. Crea una instancia para cada sesión de tu aplicación; no compartas ese objeto mutable entre personas distintas. Para sobrevivir a reinicios o pasar de un proceso a otro, guarda el ID junto al registro de tu aplicación y recupera la sesión en la petición correspondiente. Mantener vivo un objeto JavaScript no es el mecanismo de persistencia de la API.

## Utiliza los tipos y los eventos sin cambiar las operaciones

El paquete incluye las declaraciones de TypeScript del SDK. `Payload` es la unión de los payloads de nodo y terminal; `DeepReadonly` describe los datos que expone una sesión. Los type guards delimitan esa unión y comprueban el valor:

```typescript
import { isNodePayload, type DeepReadonly, type Payload } from '@execkernel/sdk';

function choiceLabels(payload: DeepReadonly<Payload> | null): string[] {
  if (!isNodePayload(payload)) return [];
  return payload.edges.map(edge => edge.label ?? String(edge.id));
}
```

Dentro de la rama comprobada, TypeScript permite acceder a `edges`. Para la rama terminal, utiliza `isTerminalPayload()` o el discriminante `type` para acceder a `outputs`. Construye un modelo de vista mutable propio cuando lo necesite tu framework. Una aserción de tipos no convierte una respuesta arbitraria en un payload válido del SDK.

La versión completa de TypeScript también declara una unión `View` para las pantallas de opciones y resultado de tu aplicación, y una unión `ChoiceResult` para las elecciones aceptadas y rechazadas. Compila con `--strict` frente a las declaraciones del paquete y utiliza las mismas operaciones que la versión JavaScript. La comprobación de tipos verifica el contrato del SDK; no demuestra que un grafo permita una elección ni que la API admita un valor de contexto.

Puedes observar los payloads de nodo y terminal mediante los eventos `session:node` y `session:terminal`. Por ejemplo:

```javascript
const stopObserving = client.on('session:terminal', payload => {
  if (isTerminalPayload(payload)) {
    console.info('Terminal reached:', payload.nodeId);
  }
});

// When the part of your application that registered the observer is disposed:
stopObserving();
```

`on()` devuelve la función que cancela la suscripción. Recuperar un snapshot localmente también puede emitir un evento de payload, por lo que un evento por sí solo no demuestra que se haya consultado la API. Estos observadores funcionan sin condicionar el resultado: sus excepciones o promesas rechazadas no cambian el desenlace de la operación. Mantén las actualizaciones esenciales de la vista y el tratamiento de errores en la operación esperada con `await`; utiliza observadores para reacciones secundarias. [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) explica los eventos de diagnóstico y sus datos.

## Servicio de aplicación completo

La [descarga del servicio y la demostración en JavaScript](https://docs.execkernel.org/examples/integration/js-session-service.cjs) contiene `toView()` y `SessionService` como código de aplicación. Puedes importarlos en tu backend. Su demostración ejecutable empieza con la práctica deshabilitada, envía deliberadamente esa elección para mostrar la recuperación, selecciona la guía, recupera la sesión y, al terminar, elimina su propia sesión de demostración.

Con el SDK y las variables de conexión a la API ya configurados, ejecuta:

```bash
EXECKERNEL_LANG=es node js-session-service.cjs
```

En la salida, `initial` y `rejected.view` contienen las opciones del nodo `10`. `rejected.accepted` vale `false` y lleva `EK-SEC-NAV-002`. Tanto `selected.view` como `resumed` muestran el resultado de la guía en el nodo `20`. Una petición real obtiene la arista de la elección de la persona en lugar de seguir la secuencia fija de la demostración.

<details>
<summary>Servicio de aplicación y demostración completos en JavaScript</summary>

```javascript
'use strict';

const {
  ExecKernelClient,
  ExecKernelError,
  isNodePayload,
  isTerminalPayload,
} = require('@execkernel/sdk');

function toView(payload) {
  if (isNodePayload(payload)) {
    return {
      kind: 'choices',
      nodeId: payload.nodeId,
      heading: payload.title ?? '',
      description: payload.description ?? '',
      choices: payload.edges.map(edge => ({
        edgeId: edge.id,
        label: edge.label ?? String(edge.id),
        enabled: edge.enabled !== false,
        availability: edge.availability ?? null,
        reason: edge.disabledReason ?? null,
      })),
    };
  }
  if (isTerminalPayload(payload)) {
    return {
      kind: 'result',
      nodeId: payload.nodeId,
      heading: payload.title ?? '',
      messages: payload.outputs.flatMap(output =>
        output.type === 'content' && typeof output.content === 'string'
          ? [output.content] : []),
      links: payload.outputs.flatMap(output =>
        (output.type === 'url' || output.type === 'redirect')
          && typeof output.url === 'string'
          ? [{ kind: output.type, label: output.label ?? output.url, url: output.url }]
          : []),
    };
  }
  throw new Error('No displayable session payload.');
}

// Application code: create one instance for one application-owned session.
class SessionService {
  constructor(client) {
    this.client = client;
    this.session = null;
  }

  get sessionId() {
    return this.session?.sessionId ?? null;
  }

  get view() {
    return toView(this.session?.currentPayload ?? null);
  }

  async start(context) {
    this.session = await this.client.startSession(context);
    return this.view;
  }

  async resume(sessionId) {
    this.session = await this.client.restoreSession(sessionId);
    return this.view;
  }

  async choose(edgeId, context = {}) {
    if (!this.session || !this.sessionId) throw new Error('Start or resume first.');
    try {
      await this.session.selectEdge(edgeId, context);
      return { accepted: true, view: this.view };
    } catch (error) {
      if (!(error instanceof ExecKernelError) || error.ekCode !== 'EK-SEC-NAV-002') {
        throw error;
      }
      // A known rejection: refresh the view; do not repeat the rejected choice.
      const view = await this.resume(this.sessionId);
      return { accepted: false, code: error.ekCode, view };
    }
  }
}

async function main() {
  const baseUrl = process.env.EXECKERNEL_BASE_URL;
  const apiKey = process.env.EXECKERNEL_API_TOKEN;
  if (!baseUrl || !apiKey) {
    throw new Error('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
  }
  const client = new ExecKernelClient({
    baseUrl,
    apiKey,
    flowId: process.env.EXECKERNEL_GRAPH_CODE || 'learning-path',
    lang: process.env.EXECKERNEL_LANG || 'en',
  });
  const service = new SessionService(client);
  try {
    const initial = await service.start({ practiceEnabled: false });
    // Deliberately submit a disabled choice to demonstrate rejection recovery.
    const rejected = await service.choose(102);
    const selected = await service.choose(101);
    const sessionId = service.sessionId;
    if (!sessionId) throw new Error('Missing session identifier.');
    const resumed = await service.resume(sessionId);
    console.log(JSON.stringify({ initial, rejected, selected, resumed }, null, 2));
  } finally {
    // Cleanup belongs to this demonstration, not to the reusable service.
    if (service.sessionId) await client.destroy(service.sessionId);
  }
}

module.exports = { toView, SessionService };

if (require.main === module) {
  main().catch(error => {
    console.error(error instanceof ExecKernelError
      ? error.ekCode
      : error instanceof Error ? error.message : 'Unexpected failure.');
    process.exitCode = 1;
  });
}
```

</details>

La [versión completa de TypeScript](https://docs.execkernel.org/examples/integration/js-session-service.cts) añade tipos para las vistas de tu aplicación sin sustituir las declaraciones del SDK. En un proyecto que ya tenga TypeScript y las declaraciones de Node.js configurados, esta compilación independiente utiliza el formato CommonJS del archivo `.cts`:

```bash
npx tsc js-session-service.cts --strict --target ES2022 --module NodeNext --moduleResolution NodeNext --lib ES2022,DOM --outDir build
EXECKERNEL_LANG=es node build/js-session-service.cjs
```

En una aplicación existente, utiliza la configuración de módulos y el proceso de compilación de tu proyecto. Las operaciones públicas del servicio siguen siendo las mismas: iniciar una sesión, recuperar su payload actual o enviar una elección y utilizar la vista recibida.
