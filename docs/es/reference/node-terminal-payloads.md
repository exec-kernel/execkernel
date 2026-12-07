---
title: "Payloads de nodo y terminal"
description: "Consulta los campos de los payloads de presentación, la disponibilidad de aristas, los idiomas seleccionados, las salidas terminales y los límites de extensión."
---

Los payloads de presentación estándar de Core se distinguen mediante `type: "node" | "terminal"`. El [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/), el [SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) y la [API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) tienen contratos de envoltorio independientes.

## Campos compartidos y discriminador de variante

El builder estándar emite todos los campos enumerados para su variante, incluidas las claves que admiten null. `edges` pertenece únicamente a un payload de nodo; `outputs` pertenece únicamente a un payload terminal.

| Campo | Tipo | Significado y valor predeterminado |
|---|---|---|
| `type` | `"node"` o `"terminal"` | Selecciona la variante del payload. Utilízalo para reconocer la finalización; una lista de salidas puede estar vacía. |
| `node_id` | Entero | ID del nodo actual. |
| `title` | Cadena | Título de los metadatos seleccionados; `""` cuando no hay metadatos disponibles. |
| `subtitle` | Cadena o null | Subtítulo seleccionado; null si está ausente. |
| `description` | Cadena o null | Descripción seleccionada; null si está ausente. |
| `extras` | Objeto/array JSON o null | Extras de los metadatos seleccionados; null si están ausentes. |
| `edges` | Array de registros de aristas | Solo variante de nodo. Elecciones salientes en el orden del grafo, incluidas las bloqueadas. |
| `outputs` | Array de registros de salida | Solo variante terminal. Salidas seleccionadas en el orden de declaración; `[]` es válido. |

El payload predeterminado no contiene el grafo completo, los operandos de condiciones, el contexto de sesión, el historial de navegación ni un identificador de sesión HTTP. Son contratos distintos. Para conocer el significado de los metadatos de presentación, consulta [Payloads y presentación](https://docs.execkernel.org/es/guides/application-integration/).

## Payload de nodo y campos de arista

| Campo en `edges[]` | Tipo | Contrato |
|---|---|---|
| `id` | Entero | ID de elección que se debe enviar a `choose()`. |
| `from`, `to` | Enteros | ID de los nodos de origen y destino. |
| `labels` | Array de registros de etiquetas seleccionados | Normalmente una etiqueta, o `[]` si no existe ninguna. No es la lista de todas las traducciones. |
| `enabled` | Booleano | False para `blocked`; true para `available` y `pending`. |
| `disabled_reason` | Cadena o null | Motivo de bloqueo legible por máquina cuando está bloqueada; en otro caso, null. |
| `availability` | `"available"`, `"pending"`, `"blocked"` | Resultado de la observación de disponibilidad de solo lectura del motor. |

Cada etiqueta seleccionada tiene tres campos:

| Campo en `labels[]` | Tipo | Significado |
|---|---|---|
| `text` | Cadena | Texto que tu aplicación puede mostrar para la elección. |
| `description` | Cadena o null | Descripción opcional. |
| `extras` | Objeto/array JSON o null | Datos de aplicación declarados en la etiqueta seleccionada. |

Las etiquetas omiten `edge_id` y `lang`; la arista que las contiene y el idioma seleccionado proporcionan esas identidades.

### Valores de disponibilidad

| `availability` | `enabled` | `disabled_reason` | Interpretación |
|---|---|---|---|
| `available` | true | null | Se han superado las comprobaciones actuales de solo lectura. |
| `pending` | true | null | Al menos una comprobación se aplaza, normalmente una regla personalizada o externa registrada. La elección efectiva debe ejecutarla. |
| `blocked` | false | Cadena de motivo | Una comprobación conocida impide la elección, como una condición false, una restricción de navegación o la caducidad de sesión. |

`enabled: true` incluye comprobaciones pendientes. Las elecciones bloqueadas siguen presentes; `disabled_reason` es un token de diagnóstico, p. ej., `context_value_failed`, `time_window_blocked`, `condition_evaluation_error`.

`PayloadBuilder` sin observaciones `EdgeAvailability` emite aristas pendientes; no evalúa las condiciones. Las llamadas al motor obtienen observaciones y vuelven a comprobar al elegir. Consulta [Condiciones y disponibilidad](https://docs.execkernel.org/es/guides/conditions/).

Inspeccionar una sesión caducada en un nodo de decisión puede devolver elecciones bloqueadas con `session_expired`. Un terminal no tiene elecciones que marcar, por lo que se rechaza la inspección de un terminal caducado en lugar de devolver sus salidas.

### Ejemplo de nodo

Payload de nodo completo: nodo de revisión 7, con arista 71 bloqueada porque `ready` es false.

```json
{
  "type": "node",
  "node_id": 7,
  "title": "Review",
  "subtitle": null,
  "description": "Check the information before confirming.",
  "extras": {
    "screen": "review"
  },
  "edges": [
    {
      "id": 71,
      "from": 7,
      "to": 8,
      "labels": [
        {
          "text": "Confirm",
          "description": null,
          "extras": {
            "icon": "check"
          }
        }
      ],
      "enabled": false,
      "disabled_reason": "context_value_failed",
      "availability": "blocked"
    }
  ]
}
```

[Descargar node-en.json](https://docs.execkernel.org/examples/reference/payload-node-terminal/node-en.json).

## Payload terminal y campos de salida

| Campo en `outputs[]` | Tipo estándar y obligatoriedad | Significado |
|---|---|---|
| `type` | Cadena obligatoria | Tipo de salida integrado o registrado. |
| `url` | Cadena o null, siempre emitido | Destino para los tipos que lo utilizan. |
| `label` | Cadena o null, siempre emitido | Texto opcional de acción. Una cadena declarada no puede estar vacía ni contener solo espacios. |
| `open_behavior` | Cadena o null, siempre emitido | Preferencia de apertura definida por la aplicación. No hay una lista de valores integrada. |
| `lang` | Cadena o null, siempre emitido | Idioma de salida; null indica una salida independiente del idioma. |
| `content` | Cadena o null, siempre emitido | Contenido que se muestra para los tipos que lo utilizan. |

La salida estándar devuelta omite su `node_id` de la definición del grafo; el terminal que la contiene ya identifica el nodo.

| Tipo integrado | Datos obligatorios de cadena no vacía | Uso previsto en la aplicación |
|---|---|---|
| `content` | `content` | Mostrar contenido. |
| `url` | `url` | Ofrecer un enlace. |
| `redirect` | `url` | Navegar cuando la aplicación decide aplicar ese resultado. |
| `mixed` | `content` y `url` | Presentar contenido y un destino relacionado juntos. |

Core no muestra las salidas ni sigue las URL. La validación de URL integrada requiere una cadena no vacía, no un esquema URI. La política de presentación y navegación corresponde a la aplicación.

### Ejemplo terminal

Payload terminal completo después de que la arista 71 alcance el terminal 8 con `ready: true`: contenido en inglés más una URL independiente del idioma.

```json
{
  "type": "terminal",
  "node_id": 8,
  "title": "Confirmed",
  "subtitle": null,
  "description": null,
  "extras": null,
  "outputs": [
    {
      "type": "content",
      "url": null,
      "label": null,
      "open_behavior": null,
      "lang": "en",
      "content": "Your confirmation is ready."
    },
    {
      "type": "url",
      "url": "https://example.org/confirmation",
      "label": "Open / Abrir",
      "open_behavior": "same_tab",
      "lang": null,
      "content": null
    }
  ]
}
```

[Descargar terminal-en.json](https://docs.execkernel.org/examples/reference/payload-node-terminal/terminal-en.json). `same_tab` está definido por la aplicación, no es una enumeración del motor.

## Selección de idioma

El motor comprueba primero que el idioma solicitado esté permitido por el grafo y su política de seguridad. Recurrir a otro idioma no elude esta comprobación. Una vez permitida la solicitud, se selecciona la presentación de la siguiente manera:

| Datos | Ámbito de selección | Orden de alternativas |
|---|---|---|
| Metadatos del nodo | Un registro de metadatos del nodo actual | Idioma solicitado, idioma predeterminado del grafo, primer idioma disponible y, finalmente, presentación vacía/null. |
| Etiqueta de arista | Una etiqueta por cada arista individual | Idioma solicitado, idioma predeterminado del grafo, primer idioma disponible y, finalmente, `labels: []`. |
| Salidas terminales | Un grupo localizado para el terminal | Grupo del idioma solicitado, grupo del idioma predeterminado, primer grupo localizado. Las salidas independientes del idioma se incluyen junto a él. |

Un registro seleccionado se utiliza como un todo. Un subtítulo ausente no se rellena con el de otro idioma de metadatos. Del mismo modo, si un grupo de salidas en español tiene contenido pero ninguna URL, el motor no añade una URL en inglés para completarlo. Incluye una salida independiente del idioma cuando deba acompañar a todos los grupos seleccionados.

La selección de salidas conserva el orden original de declaración, incluidas las salidas independientes del idioma intercaladas con las localizadas. Los metadatos y las etiquetas no emiten un campo de idioma seleccionado; las salidas conservan su propio `lang`. El primer idioma disponible del grafo se basa en el orden de los registros almacenados, por lo que es una alternativa, no un servicio de traducción automática.

## Sanitización y datos de extensión

El `NoopPayloadSanitizer` predeterminado deja la presentación sin cambios. Un `PayloadSanitizerInterface` proporcionado recibe `title`, `subtitle` y `description` del nodo y los arrays de etiquetas seleccionados. No procesa `extras` de los metadatos de primer nivel ni los registros de salida terminal. Ten en cuenta explícitamente estos límites de campos al implementar un sanitizador de presentación.

Los `extras` de metadatos y etiquetas conservan datos declarativos de la aplicación. Un tipo terminal registrado añade un validador, no campos arbitrarios a `TerminalOutput`.

Un hook de salida puede personalizar la presentación y añadir datos declarativos de extensión. La aplicación y la extensión deben acordar esos campos adicionales. El motor hace cumplir estos límites después de los hooks:

- El payload debe conservar el `type` y el `node_id` reales.
- Un terminal no puede contener `edges`; un nodo de decisión no puede recibir `outputs`.
- Cada arista conservada debe ser una elección real distinta con sus `from` y `to` originales.
- Los campos de disponibilidad se restablecen a partir de las observaciones del motor; un hook no puede hacer disponible una arista bloqueada.
- Las salidas terminales proporcionadas por un hook deben formar una lista y superar las comprobaciones de campos y del registro de salidas.
- El payload final, incluidas las extensiones, debe ajustarse al límite de tamaño.

Los hooks pueden filtrar o reordenar aristas válidas. Los campos adicionales de presentación pertenecen al contrato de extensión. Consulta [Contratos de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

### Datos de depuración opcionales

Cuando se solicita depuración y se configura un `DebugPayloadBuilder`, el motor añade `debug.edges`. Es una extensión de observación, no un cambio en los campos de disponibilidad normales.

| Campo de depuración de arista | Tipo / significado |
|---|---|
| `edge_id` | ID entero de elección. |
| `allowed` | True para disponible, false para bloqueada, null para pendiente. Este campo que admite null está en debug, no en el registro normal de arista. |
| `availability` | Los mismos tres valores de disponibilidad. |
| `conditions` | Lista de observaciones que contiene `rule`, `result` (`pass`, `fail`, `pending`) y `reason`/`ek_code` opcionales. |
| `blocked` | Null, o un objeto con `type`, `rule`, `reason`, `ek_code`, `context`. |
| `pending_reason` | Cadena o null, como `evaluation_deferred`. |

La depuración predeterminada elimina los operandos de regla y los contextos de condición. El contexto de bloqueo normalmente está vacío; los diagnósticos de caducidad de sesión pueden conservar determinados instantes operativos y límites. `DebugPayloadBuilder(includeContext: true)` habilita explícitamente detalles más completos para herramientas de confianza. [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) describe los límites de diagnóstico relacionados.

## Contrato de tamaño y fallo

| Payload | Tamaño máximo codificado |
|---|---|
| Nodo | 65.536 bytes (64 KiB) |
| Terminal | 131.072 bytes (128 KiB) |

Core cuenta los bytes de `json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`. Se admite la igualdad con el límite; un resultado mayor lanza `PayloadTooLargeException`. El motor vuelve a comprobar después de los hooks de salida y la extensión de depuración, por lo que sus datos también cuentan. Rechaza el payload en lugar de truncarlo.

Estos límites se aplican al payload de presentación, no al envoltorio HTTP completo. La política de idiomas, una revisión que no coincide y las extensiones no válidas también pueden rechazar la creación del payload.
