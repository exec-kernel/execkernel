---
title: "Builders, payloads y snapshots de sesión"
description: "Prepara entradas del SDK, convierte payloads en datos de tu aplicación y guarda representaciones locales de la sesión sin confundirlas con el estado del backend."
---

Los helpers del SDK facilitan el trabajo que rodea a una operación de sesión. Un **builder** prepara un objeto de entrada a partir de los valores que aporta tu aplicación. Un **payload** describe las opciones actuales o el resultado terminal. Un **snapshot de sesión** guarda la representación que tiene el cliente para que tu aplicación pueda leerla de nuevo.

Son objetos con funciones diferentes. Construir una elección no la ejecuta, e importar un snapshot no recrea ni hace retroceder la sesión conservada en el backend. El cambio real se realiza mediante una operación del cliente. Esta guía conecta los helpers con el [SDK de PHP](https://docs.execkernel.org/es/integration/local-php-sdk/) y el [SDK de JavaScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/) que ya tengas configurados en tu aplicación.

## Prepara una elección con datos de tu aplicación

Los builders de contexto permiten reunir los datos que utiliza un grafo sin cambiar un objeto de entrada existente. Los builders de elección combinan el ID de la arista seleccionada con campos opcionales de contexto e idioma. Tanto en PHP como en JavaScript, sus métodos `with…()` devuelven nuevos builders: conserva el valor devuelto.

Retomamos el grafo `learning-path` presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Ofrece una guía mediante la arista `101` y práctica mediante la `102`; la práctica requiere el booleano `practiceEnabled`. Aquí, tu aplicación parte de una configuración con la práctica deshabilitada y la habilita después de comprobar que el ejercicio está disponible:

```javascript
const { ContextBuilder, EdgeChoiceBuilder } = require('@execkernel/sdk');

const base = ContextBuilder.from({ practiceEnabled: false });
const context = base.with('practiceEnabled', true);
const choice = new EdgeChoiceBuilder()
  .withEdgeId(101)
  .withContext(context)
  .toObject();
```

`base` sigue representando `{ practiceEnabled: false }`. `context` es otro builder; `choice` es un fragmento de petición formado por datos:

```json
{
  "edge_id": 101,
  "context": { "practiceEnabled": true }
}
```

El equivalente en PHP utiliza `toArray()` para obtener los mismos campos:

```php
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;

$base = ContextBuilder::from(['practiceEnabled' => false]);
$context = $base->with('practiceEnabled', true);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(101)
    ->withContext($context)
    ->toArray();
```

`with()` sustituye un valor de contexto, `remove()` elimina una clave y `merge()` combina los valores existentes con otros nuevos, dando prioridad a los nuevos cuando coinciden las claves. Estas operaciones producen otro builder. El array u objeto devuelto es una copia de datos; modificarlo no cambia el builder que lo produjo.

### Pasa los campos a la operación

Un builder de elección prepara datos; no sabe a qué sesión pertenecen ni si la arista está disponible. Con una `session` existente en JavaScript, pasa sus campos a `selectEdge()`:

```javascript
const payload = await session.selectEdge(choice.edge_id, choice.context ?? {});
```

En PHP, `$state` es el `SessionStateDTO` devuelto por un cliente local o remoto configurado:

```php
$next = $client->navigate($state, $choice['edge_id'], $choice['context'] ?? []);
```

La operación de JavaScript actualiza esa `Session` y devuelve su payload. La de PHP devuelve un nuevo DTO en `$next`; utilízalo para preparar la siguiente vista. Ambos clientes añaden la identidad de sesión que necesita la operación.

Los builders pueden añadir `lang` mediante `withLang()`, pero los métodos anteriores aceptan un ID de arista y contexto, no un objeto completo de elección. Un campo `lang` en un builder separado no cambia el idioma utilizado por esas llamadas. En la API independiente, el idioma guardado se elige al iniciar la sesión. Solicitar otro `lang` al recuperarla cambia solo esa respuesta; las elecciones posteriores siguen usando el idioma guardado. Si construyes las peticiones HTTP directamente, aporta también el ID de sesión requerido, como explica [Integración con la API HTTP](https://docs.execkernel.org/es/integration/http-api/).

### Respeta el contrato de contexto del destino

Los builders hacen comprobaciones locales de los datos. No demuestran que la API o el motor vayan a admitir todos los valores que pueden representar:

| Valor de contexto | Builders de contexto de PHP y JavaScript | API HTTP independiente |
| --- | --- | --- |
| String, booleano o número finito admitido | Admitido | Admitido como valor |
| `null` como valor | Admitido | Rechazado |
| Lista plana de valores escalares y `null` | Admitida | Rechazada |
| Objeto anidado o lista anidada | Rechazado | Rechazado |

Los números de JavaScript también deben respetar su rango de enteros seguros cuando representan enteros. La API exige un objeto de contexto con claves de texto válidas; cada valor es un string, un número o un booleano. Por tanto, un builder puede producir correctamente `{ tags: ['intro'] }` y, aun así, el envío de ese contexto a la API se rechazará con HTTP `400` y `EK-INPUT-400`.

El tipo general `Context` del SDK de JavaScript puede representar más estructuras JSON que `ContextBuilder`. Ese tipo más amplio no amplía los valores admitidos por la API independiente. Una integración local también puede imponer su propia política de contexto del motor. Prepara las entradas para el destino que utilices; conserva las listas de presentación en tu aplicación cuando el grafo solo necesite un dato como `practiceEnabled`.

| Componente | Qué hace para esta elección |
| --- | --- |
| Builder | Crea un valor de datos y comprueba su estructura local. |
| Cliente del SDK | Envía la operación o llama al adaptador local, valida la respuesta y expone los datos de sesión. |
| API o motor local | Comprueba la sesión real, el grafo, la política de contexto y la arista seleccionada. |
| Tu aplicación | Aporta datos fiables, decide cuándo enviar y prepara el resultado para la persona que la utiliza. |

## Convierte el payload en los datos que necesita tu pantalla

Un payload reúne los datos de presentación del grafo para la posición actual. Los metadatos del nodo aportan un título o una descripción, las etiquetas de las aristas dan nombre a las opciones y los outputs terminales ofrecen resultados que tu aplicación puede presentar o utilizar. [Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/) desarrolla esos conceptos.

Los SDK exponen la misma distinción con los recursos de cada lenguaje:

| Tarea | JavaScript | PHP |
| --- | --- | --- |
| Obtener el payload | `session.currentPayload` | `$state->payload` |
| Reconocer opciones | `isNodePayload(payload)` o `payload.type === 'node'` tras comprobar que no sea null | `$payload instanceof NodePayloadDTO` |
| Reconocer un terminal | `isTerminalPayload(payload)` o `payload.type === 'terminal'` | `$payload instanceof TerminalPayloadDTO` |
| Leer la identidad del nodo | `payload.nodeId` | `$payload->nodeId` |
| Leer opciones o resultados | `payload.edges` / `payload.outputs` | `$payload->edges` / `$payload->outputs` |

JavaScript normaliza los nombres de presentación, incluidos `edge.label`, `edge.disabledReason` y `openBehavior` en los outputs. Los DTOs de payload de PHP conservan arrays para cada arista, etiqueta y output. Por eso, una vista PHP puede leer el texto seleccionado en `labels` cuando no haya un `label` directo:

```php
use ExecKernel\DTO\NodePayloadDTO;

$payload = $state->payload;
if ($payload instanceof NodePayloadDTO) {
    $choices = array_map(static fn (array $edge): array => [
        'edgeId' => $edge['id'],
        'label' => $edge['label'] ?? $edge['labels'][0]['text'] ?? (string) $edge['id'],
        'enabled' => ($edge['enabled'] ?? true) !== false,
    ], $payload->edges);
}
```

Para el nodo inicial, esa transformación produce «Leer la guía» y «Practicar en el navegador», asociadas a los IDs `101` y `102`. Conserva los IDs al representar los controles: la etiqueta es texto de presentación y el ID identifica la elección que se envía. Si tu interfaz explica las opciones bloqueadas o pendientes, incluye también su disponibilidad y motivo; las filas del payload PHP utilizan `disabled_reason`, mientras que JavaScript expone `disabledReason`.

En un terminal, lee `outputs`. Un output `content` puede aportar un mensaje, y los outputs `url` o `redirect` pueden aportar destinos. Tu aplicación decide cómo mostrarlos o seguirlos. Los ejemplos completos de esta página preparan listas de mensajes y enlaces; no navegan automáticamente.

Los clientes de alto nivel ya hidratan las respuestas para obtener estas representaciones del SDK. **Hidratar** significa comprobar los campos recibidos y crear el DTO o payload normalizado correspondiente. Los campos de solo lectura de los DTOs de PHP y los datos inmutables de la sesión JavaScript ayudan a mantener estable el resultado recibido. Crea un modelo de vista de tu aplicación cuando necesites otros nombres, valores de reserva o datos mutables para la interfaz.

## Guarda un snapshot del cliente JavaScript

Un snapshot resulta útil cuando tu aplicación quiere conservar lo último que mostró o mantener una representación local entre pasos. Recoge los datos disponibles en ese momento; después, el backend puede avanzar o eliminar su sesión.

`session.export()` devuelve un objeto de datos independiente. Al serializarlo, tu aplicación obtiene un valor que puede guardar con su propio mecanismo de almacenamiento:

```javascript
const savedJson = JSON.stringify(session.export());
```

La representación exportada contiene esta información cuando está disponible:

| Campo | Significado en el snapshot |
| --- | --- |
| `sessionId` | Identidad de la sesión del backend. No contiene esa sesión del backend. |
| `state` | Datos de sesión recibidos por el cliente, como posición, contexto, historial y marcas de tiempo. |
| `payload` | Opciones u outputs terminales representados localmente al exportar. |
| `flowId` y `lang` | Identificador de grafo e idioma de presentación del cliente. |
| `correlationId` | Valor de correlación del cliente, que puede ser `null`. |

Por ejemplo, esta ilustración reducida conserva los campos necesarios para entender la pantalla inicial. Un `export()` real también conserva los demás campos de estado recibidos de la API:

```json
{
  "sessionId": "saved-session-id",
  "flowId": "learning-path",
  "lang": "es",
  "state": {
    "current_node": 10,
    "context": { "practiceEnabled": true }
  },
  "payload": {
    "type": "node",
    "nodeId": 10,
    "title": "¿Cómo quieres aprender?",
    "edges": [
      { "id": 101, "label": "Leer la guía", "enabled": true },
      { "id": 102, "label": "Practicar en el navegador", "enabled": true }
    ]
  },
  "correlationId": null
}
```

`state.current_node` y `payload.nodeId` describen la misma posición. Esa correspondencia permite al SDK rechazar combinaciones incoherentes durante la importación. No demuestra que el nodo `10` siga siendo la posición actual en el backend.

El snapshot no exporta el transporte HTTP, la credencial de la API ni los observadores de eventos. Puede contener contexto y datos de presentación de tu aplicación, por lo que debes guardarlo con las reglas de acceso adecuadas para esos datos. Modificar el objeto exportado no cambia la `Session` activa.

### Decide si reconstruir la representación local o consultar la API

Hay tres operaciones útiles, con consecuencias diferentes:

| Operación | Qué cambia |
| --- | --- |
| `new Session().import(snapshot)` | Crea una representación local sin transporte configurado. No hace ninguna petición HTTP. |
| `client.restoreSession(snapshot)` con `state` o `payload` | Crea una representación local conectada al transporte de ese cliente. No hace una petición de reanudación. |
| `client.restoreSession(sessionId)` | Solicita a la API la sesión conservada y construye la representación local con su respuesta. |

Un objeto que solo contenga `sessionId` también sigue la vía de reanudación remota. Pasar el snapshot completo sigue la vía de reconstrucción local aunque el método sea asíncrono.

La distinción se ve al guardar un snapshot antes de seleccionar la guía:

```javascript
const sessionId = session.sessionId;
if (!sessionId) throw new Error('Missing session identifier.');

const savedJson = JSON.stringify(session.export());
await session.selectEdge(101);

const cached = await client.restoreSession(JSON.parse(savedJson));
const current = await client.restoreSession(sessionId);
```

`cached.currentPayload` sigue describiendo las opciones del nodo `10`. `current.currentPayload` describe el terminal `20` y «Guía seleccionada». La primera llamada ha leído datos guardados del cliente; la segunda ha preguntado a la API qué contiene ahora la sesión.

Importar en una `Session` existente valida y sustituye su representación local. Una importación inválida conserva intacta la representación anterior. No guarda nada en el almacén del backend, no recrea una sesión expirada ni cambia allí la posición del grafo. Si vas a continuar un proceso que puede haber cambiado desde otro lugar, recupera su estado actual en el backend en lugar de considerar vigentes las opciones guardadas.

## Serializa los datos de sesión en PHP

El SDK de PHP ofrece `StateSerializer` para un `SessionStateDTO`. `encode()` crea JSON; `decode()` hidrata un nuevo DTO a partir de ese JSON:

```php
use ExecKernel\Serializer\StateSerializer;

$savedJson = StateSerializer::encode($state);
$next = $client->navigate($state, 101);
$cached = StateSerializer::decode($savedJson);
$current = $client->resume($state->sessionId, 'es');
```

Como en el ejemplo JavaScript, `$cached` describe las opciones iniciales y `$current` describe el terminal de la guía. Decodificar el JSON anterior no ha llamado al motor ni ha sobrescrito la sesión almacenada. Este mecanismo trabaja con la representación DTO del SDK; la serialización del almacén del backend y su integridad son otro asunto, tratado en [Serialización e integridad de la sesión](https://docs.execkernel.org/es/state/serialization-integrity/).

El DTO codificado sitúa `session_id`, `node_id`, `context`, `history` e `is_terminal` en el primer nivel, con `lang` y `payload` cuando están presentes. Es una proyección del DTO del SDK, no una copia completa de todos los campos de estado del backend.

`SessionSnapshotBuilder` de PHP construye otro contenedor: un `sessionId` exterior con `state`, `payload`, `flowId`, `lang` y `correlationId` opcionales. Resulta útil cuando tu aplicación quiere reunir esas piezas en un snapshot explícito del cliente. Para construirlo a partir del JSON del DTO anterior, separa el payload de los campos de estado:

```php
use ExecKernel\Builders\SessionSnapshotBuilder;

$stateFields = json_decode($savedJson, true, 512, JSON_THROW_ON_ERROR);
$payloadFields = $stateFields['payload'] ?? null;
unset($stateFields['payload']);

$snapshot = new SessionSnapshotBuilder(
    sessionId: $state->sessionId,
    state: $stateFields,
    payload: $payloadFields,
    flowId: 'learning-path',
    lang: 'es',
);
$savedEnvelope = $snapshot->toJson();
```

El builder comprueba los campos suministrados y la coherencia entre estado y payload. `SessionSnapshotBuilder::fromArray()` permite leer de nuevo ese contenedor, incluidos los alias snake_case admitidos. Construye datos; no llama a un almacén de sesiones.

Distingue ambos formatos. Utiliza `StateSerializer::decode()` para JSON creado por `StateSerializer::encode()`. Utiliza `SessionSnapshotBuilder::fromArray()` para un contenedor de snapshot ya decodificado. Ninguna de esas operaciones restaura el backend. Para leer la sesión conservada mediante un cliente PHP, llama a `resume()` con su ID.

## Ejemplos completos: compara la vista guardada y la actual

El [ejemplo completo de JavaScript](https://docs.execkernel.org/examples/integration/helpers-session-snapshot.cjs) utiliza una API configurada que contiene `learning-path`. El [ejemplo completo de PHP](https://docs.execkernel.org/examples/integration/helpers-payload-snapshot.php) utiliza el SDK local y un directorio de grafos con la [definición de learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json). Ambos utilizan el SDK instalado en tu aplicación.

Cada ejemplo construye una elección, inicia la sesión con la práctica habilitada, guarda su representación local, selecciona la guía y compara la vista guardada con la actual del backend. Al terminar, elimina su propia sesión de demostración.

```bash
EXECKERNEL_LANG=es node helpers-session-snapshot.cjs
EXECKERNEL_LANG=es php helpers-payload-snapshot.php ./graphs ./var/helper-sessions
```

El programa JavaScript utiliza `EXECKERNEL_BASE_URL` y `EXECKERNEL_API_TOKEN` de tu configuración de API. El programa PHP recibe el directorio de grafos y un directorio de sesiones con permiso de escritura; sitúalo junto al directorio `vendor` de tu aplicación. Estos comandos utilizan una integración ya preparada, sin instalar otro entorno.

| Salida | Qué puede mostrar tu aplicación |
| --- | --- |
| `baseContext` | `practiceEnabled` sigue siendo `false` en el builder original. |
| `request` | Arista `101` con un contexto separado que contiene `practiceEnabled: true`. |
| `cachedView` | «¿Cómo quieres aprender?» con las dos opciones originales. |
| `backendView` | «Guía seleccionada», su mensaje y el enlace a la guía. |
| `detachedView` de JavaScript | Las mismas opciones guardadas, reconstruidas sin transporte. |
| `snapshotFields` de PHP | Los campos separados `sessionId`, `state`, `payload`, `flowId` y `lang` del contenedor. |

<details>
<summary>Ejemplo completo de snapshot en JavaScript</summary>

```javascript
'use strict';

const {
  ExecKernelClient,
  ExecKernelError,
  ContextBuilder,
  EdgeChoiceBuilder,
  Session,
  isNodePayload,
  isTerminalPayload,
} = require('@execkernel/sdk');

function viewFor(session) {
  const payload = session.currentPayload;
  if (isNodePayload(payload)) {
    return {
      heading: payload.title ?? '',
      choices: payload.edges.map(edge => ({
        edgeId: edge.id,
        label: edge.label ?? String(edge.id),
        enabled: edge.enabled !== false,
      })),
    };
  }
  if (isTerminalPayload(payload)) {
    return {
      heading: payload.title ?? '',
      messages: payload.outputs.flatMap(output =>
        output.type === 'content' && typeof output.content === 'string'
          ? [output.content] : []),
      links: payload.outputs.flatMap(output =>
        (output.type === 'url' || output.type === 'redirect')
          && typeof output.url === 'string'
          ? [{ label: output.label ?? output.url, url: output.url }] : []),
    };
  }
  throw new Error('No displayable payload.');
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
  const base = ContextBuilder.from({ practiceEnabled: false });
  const context = base.with('practiceEnabled', true);
  const choice = new EdgeChoiceBuilder()
    .withEdgeId(101)
    .withContext(context)
    .toObject();

  const live = await client.startSession(context.toObject());
  const sessionId = live.sessionId;
  if (!sessionId) throw new Error('Missing session identifier.');
  try {
    const savedJson = JSON.stringify(live.export());
    await live.selectEdge(choice.edge_id, choice.context ?? {});

    // Both operations below restore a local representation, without HTTP.
    const detached = new Session().import(JSON.parse(savedJson));
    const cached = await client.restoreSession(JSON.parse(savedJson));

    // Passing the identifier instead makes a request to the API.
    const backend = await client.restoreSession(sessionId);
    console.log(JSON.stringify({
      baseContext: base.toObject(),
      request: choice,
      detachedView: viewFor(detached),
      cachedView: viewFor(cached),
      backendView: viewFor(backend),
    }, null, 2));
  } finally {
    await client.destroy(sessionId);
  }
}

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

<details>
<summary>Ejemplo completo de builders, payloads y snapshots en PHP</summary>

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;
use ExecKernel\Builders\SessionSnapshotBuilder;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Serializer\StateSerializer;

function viewFor(SessionStateDTO $state): array
{
    $payload = $state->payload;
    if ($payload instanceof NodePayloadDTO) {
        return [
            'heading' => $payload->title ?? '',
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['label'] ?? $edge['labels'][0]['text'] ?? (string) $edge['id'],
                'enabled' => ($edge['enabled'] ?? true) !== false,
            ], $payload->edges),
        ];
    }
    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        $links = [];
        foreach ($payload->outputs as $output) {
            if (($output['type'] ?? null) === 'content' && is_string($output['content'] ?? null)) {
                $messages[] = $output['content'];
            }
            if (in_array($output['type'] ?? null, ['url', 'redirect'], true)
                && is_string($output['url'] ?? null)) {
                $links[] = ['label' => $output['label'] ?? $output['url'], 'url' => $output['url']];
            }
        }
        return ['heading' => $payload->title ?? '', 'messages' => $messages, 'links' => $links];
    }
    throw new RuntimeException('No displayable payload.');
}

$graphDirectory = $argv[1] ?? __DIR__ . '/graphs';
$sessionDirectory = $argv[2] ?? __DIR__ . '/var/helper-sessions';
$lang = getenv('EXECKERNEL_LANG') ?: 'en';

$client = new ExecKernelLocalClient(
    ExecKernelLocalBootstrap::fromFilesystem($graphDirectory, $sessionDirectory),
);
$base = ContextBuilder::from(['practiceEnabled' => false]);
$context = $base->with('practiceEnabled', true);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(101)
    ->withContext($context)
    ->toArray();

$started = $client->start('learning-path', $context->toArray(), $lang);
try {
    // The serializer round-trips the SDK's SessionStateDTO.
    $savedJson = StateSerializer::encode($started);

    // A snapshot envelope keeps state and payload as separate siblings.
    $stateFields = json_decode($savedJson, true, 512, JSON_THROW_ON_ERROR);
    $payloadFields = $stateFields['payload'] ?? null;
    unset($stateFields['payload']);
    $snapshot = new SessionSnapshotBuilder(
        sessionId: $started->sessionId,
        state: $stateFields,
        payload: $payloadFields,
        flowId: 'learning-path',
        lang: $lang,
    );
    $savedEnvelope = $snapshot->toJson();
    $envelope = SessionSnapshotBuilder::fromArray(
        json_decode($savedEnvelope, true, 512, JSON_THROW_ON_ERROR),
    )->toArray();

    $finished = $client->navigate($started, $choice['edge_id'], $choice['context'] ?? []);

    // This decode only recreates the old DTO; the backend remains at the terminal.
    $cached = StateSerializer::decode($savedJson);
    $backend = $client->resume($started->sessionId, $lang);

    echo json_encode([
        'baseContext' => $base->toArray(),
        'request' => $choice,
        'cachedView' => viewFor($cached),
        'backendView' => viewFor($backend),
        'snapshotFields' => array_keys($envelope),
        'snapshotNode' => $envelope['state']['node_id'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $client->destroy($started->sessionId);
}
```

</details>
