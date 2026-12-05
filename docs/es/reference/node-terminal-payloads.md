---
title: "Payloads de nodo y terminal"
description: "Consulta los campos de presentación, la disponibilidad de aristas, la selección de idioma, los outputs terminales y los límites de extensión."
---

Un payload de presentación describe el nodo que muestra tu aplicación. Su `type` es `node`, con elecciones en `edges`, o `terminal`, con resultados en `outputs`. Ambas variantes contienen el título, la descripción y los extras de metadatos seleccionados para el nodo.

Esta página especifica el payload estándar del core. `EngineResult` lo contiene junto al estado de sesión; los objetos SDK y las respuestas HTTP lo envuelven o exponen mediante sus propios contratos. Consulta las referencias del [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/), [SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) y [API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) para esas estructuras envolventes.

## Campos compartidos y discriminador de variante

El constructor estándar emite todos los campos indicados para su variante, incluidas las claves nullable. `edges` sólo pertenece al payload de nodo; `outputs`, al de terminal.

| Campo | Tipo | Significado y valor por defecto |
|---|---|---|
| `type` | `"node"` o `"terminal"` | Selecciona la variante. Utilízalo para reconocer la finalización; la lista de outputs puede estar vacía. |
| `node_id` | Entero | ID del nodo actual. |
| `title` | Cadena | Título del metadato seleccionado; `""` si no hay metadatos disponibles. |
| `subtitle` | Cadena o null | Subtítulo seleccionado; null si falta. |
| `description` | Cadena o null | Descripción seleccionada; null si falta. |
| `extras` | Objeto/array JSON o null | Extras del metadato seleccionado; null si faltan. |
| `edges` | Array de registros de arista | Sólo variante nodo. Elecciones salientes en el orden del grafo, incluidas las bloqueadas. |
| `outputs` | Array de registros de output | Sólo variante terminal. Outputs seleccionados en el orden declarado; `[]` es válido. |

El payload predeterminado no contiene el grafo completo, los operandos de condiciones, el contexto de sesión, el historial ni un identificador de sesión HTTP. Son otros contratos. [Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/) explica el significado de los metadatos de presentación.

## Payload de nodo y campos de arista

Este payload completo describe una pantalla de revisión en el nodo `7`. La arista `71` lleva al terminal `8`, pero su condición `context_value` requiere `ready: true` y la aplicación suministró `ready: false`. La etiqueta en español ya está seleccionada:

```json
{
  "type": "node",
  "node_id": 7,
  "title": "Revisión",
  "subtitle": null,
  "description": "Revisa la información antes de confirmar.",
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
          "text": "Confirmar",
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

Puedes descargar los mismos datos en [node-es.json](../../examples/reference/payload-node-terminal/node-es.json).

| Campo de `edges[]` | Tipo | Contrato |
|---|---|---|
| `id` | Entero | ID de elección que se pasa a `choose()`. |
| `from`, `to` | Enteros | IDs de los nodos de origen y destino. |
| `labels` | Array de etiquetas seleccionadas | Normalmente una etiqueta, o `[]` si no existe ninguna. No contiene todas las traducciones. |
| `enabled` | Booleano | False para `blocked`; true para `available` y `pending`. |
| `disabled_reason` | Cadena o null | Motivo de bloqueo procesable por la aplicación; null si no está bloqueada. |
| `availability` | `"available"`, `"pending"`, `"blocked"` | Resultado de la observación de disponibilidad del motor, que no modifica el estado. |

Cada etiqueta seleccionada tiene tres campos:

| Campo de `labels[]` | Tipo | Significado |
|---|---|---|
| `text` | Cadena | Texto que tu aplicación puede mostrar para la elección. |
| `description` | Cadena o null | Descripción opcional. |
| `extras` | Objeto/array JSON o null | Datos de aplicación declarados en la etiqueta seleccionada. |

La etiqueta no repite `edge_id` ni `lang`. La arista que la contiene la identifica y la selección de idioma ya se ha realizado. Tu aplicación puede mostrar el título de revisión y el texto de la elección, y utilizar `extras.screen` o `extras.icon` según su propio contrato de interfaz.

### Valores de disponibilidad

| `availability` | `enabled` | `disabled_reason` | Interpretación |
|---|---|---|---|
| `available` | true | null | Las comprobaciones actuales de consulta se han superado. |
| `pending` | true | null | Al menos una comprobación se ha aplazado, normalmente una regla personalizada o externa registrada. La elección real debe ejecutarla. |
| `blocked` | false | Cadena de motivo | Una comprobación conocida impide la elección, por ejemplo una condición falsa, una restricción de navegación o una sesión expirada. |

Por tanto, `enabled: true` no significa que todas las reglas ya se hayan ejecutado correctamente. Las elecciones bloqueadas siguen presentes para que tu aplicación decida cómo mostrarlas. `disabled_reason` es un código como `context_value_failed`, `time_window_blocked` o `condition_evaluation_error`, no un mensaje traducido para la pantalla.

Llamar directamente a `PayloadBuilder` sin observaciones `EdgeAvailability` produce aristas pendientes; el constructor no evalúa condiciones. Las operaciones públicas del motor obtienen las observaciones antes de construir el payload. Al elegir, el motor evalúa de nuevo con el estado candidato y el instante real; un payload mostrado anteriormente no reserva permiso. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla la distinción entre consultar y elegir.

Consultar una sesión expirada en un nodo de decisión puede devolver elecciones bloqueadas con `session_expired`. Un terminal no tiene elecciones que marcar, por lo que su consulta expirada se rechaza en lugar de devolver los outputs.

## Payload de terminal y campos de output

En el mismo ejemplo de revisión, elegir la arista `71` con `ready: true` validado alcanza el terminal `8`. Este payload completo devuelve contenido en español y un enlace independiente del idioma:

```json
{
  "type": "terminal",
  "node_id": 8,
  "title": "Confirmado",
  "subtitle": null,
  "description": null,
  "extras": null,
  "outputs": [
    {
      "type": "content",
      "url": null,
      "label": null,
      "open_behavior": null,
      "lang": "es",
      "content": "Tu confirmación está lista."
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

Descarga [terminal-es.json](../../examples/reference/payload-node-terminal/terminal-es.json). La aplicación muestra el contenido y ofrece el enlace. `same_tab` es una preferencia elegida para este ejemplo; no es un enum de ExecKernel ni una navegación que realice el motor.

| Campo de `outputs[]` | Tipo y presencia estándar | Significado |
|---|---|---|
| `type` | Cadena obligatoria | Tipo de output integrado o registrado. |
| `url` | Cadena o null, siempre emitido | Destino de los tipos que lo utilizan. |
| `label` | Cadena o null, siempre emitido | Texto opcional de acción. Una cadena declarada debe tener contenido. |
| `open_behavior` | Cadena o null, siempre emitido | Preferencia de apertura propia de la aplicación. Sin lista integrada de valores. |
| `lang` | Cadena o null, siempre emitido | Idioma del output; null indica que es independiente del idioma. |
| `content` | Cadena o null, siempre emitido | Contenido que muestran los tipos que lo utilizan. |

El output estándar devuelto omite el `node_id` de la definición del grafo: el terminal que lo contiene ya identifica el nodo.

| Tipo integrado | Cadenas no vacías obligatorias | Uso previsto en la aplicación |
|---|---|---|
| `content` | `content` | Mostrar contenido. |
| `url` | `url` | Ofrecer un enlace. |
| `redirect` | `url` | Navegar cuando la aplicación decide aplicar ese resultado. |
| `mixed` | `content` y `url` | Presentar juntos un contenido y su destino relacionado. |

Los outputs son datos. El core no renderiza su contenido ni sigue URLs. Su comprobación integrada de URL exige una cadena no vacía, no un esquema de URI concreto. La política de presentación y navegación de tu aplicación determina cómo utilizar esos datos. [Outputs terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica su configuración y el comportamiento de la aplicación.

## Selección de idioma

El motor comprueba primero que el idioma solicitado esté permitido por el grafo y su política de seguridad. Las alternativas de presentación no eluden esa comprobación. Cuando la solicitud está permitida, se selecciona así:

| Dato | Ámbito de selección | Orden de alternativas |
|---|---|---|
| Metadatos de nodo | Un registro para el nodo actual | Idioma solicitado, idioma por defecto del grafo, primer idioma disponible y, finalmente, presentación vacía/null. |
| Etiqueta de arista | Una etiqueta para cada arista | Idioma solicitado, idioma por defecto, primer idioma disponible y, finalmente, `labels: []`. |
| Outputs terminales | Un grupo localizado para el terminal | Grupo del idioma solicitado, grupo del idioma por defecto, primer grupo localizado. Los outputs independientes del idioma se incluyen junto a él. |

El registro seleccionado se utiliza completo. Un subtítulo ausente no se rellena con el de otro idioma. De igual modo, si el grupo de outputs en español tiene contenido pero no URL, el motor no añade una URL inglesa para completarlo. Declara un output independiente del idioma cuando deba acompañar a cualquier grupo seleccionado.

La selección de outputs conserva el orden original, incluidos los independientes del idioma intercalados con los localizados. Los metadatos y las etiquetas no emiten un campo de idioma seleccionado; los outputs conservan su propio `lang`. El primer idioma disponible depende del orden almacenado de registros: es una alternativa de presentación, no un servicio de traducción automática.

## Saneamiento y datos de extensión

El `NoopPayloadSanitizer` predeterminado conserva la presentación. Un `PayloadSanitizerInterface` suministrado recibe `title`, `subtitle`, `description` del nodo y los arrays de etiquetas seleccionadas. No procesa los `extras` superiores del metadato ni los registros de output terminal. Ten en cuenta estos límites de campos al implementar un saneador de presentación.

Los `extras` estándar de metadatos y etiquetas conservan datos declarativos de la aplicación. Registrar un tipo terminal nuevo añade un validador; no añade propiedades arbitrarias de almacenamiento a `TerminalOutput`. Los campos que el modelo no almacena no se copian automáticamente al output estándar.

Un hook de salida puede personalizar la presentación y añadir datos declarativos de extensión. La aplicación y la extensión deben acordar esos campos adicionales. Después de los hooks, el motor exige:

- Conservar el `type` y `node_id` reales.
- No incluir `edges` en un terminal ni `outputs` en un nodo de decisión.
- Que cada arista conservada sea una elección real y distinta, con sus `from` y `to` originales.
- Restaurar los campos de disponibilidad a partir de las observaciones del motor: el hook no puede habilitar una arista bloqueada.
- Que los outputs aportados por un hook formen una lista y superen el registro de tipos y las comprobaciones de campos.
- Que el payload final, incluidas las extensiones, respete el límite de tamaño.

Los hooks pueden filtrar o reordenar registros válidos de arista; no tienen que conservar todas las elecciones mostradas. Las tablas anteriores especifican la salida del constructor estándar; cada extensión debe documentar su contrato de presentación adicional. Véase [Manifiestos de plugins y contratos de extensión](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

### Datos de depuración opcionales

Si se solicita depuración y hay un `DebugPayloadBuilder` configurado, el motor añade `debug.edges`. Es una extensión de observación; no cambia los campos normales de disponibilidad.

| Campo de arista en debug | Tipo y significado |
|---|---|
| `edge_id` | ID entero de elección. |
| `allowed` | true si está disponible, false si está bloqueada, null si está pendiente. Este campo nullable pertenece a debug, no al registro normal. |
| `availability` | Los mismos tres valores de disponibilidad. |
| `conditions` | Lista de observaciones con `rule`, `result` (`pass`, `fail`, `pending`) y `reason`/`ek_code` opcionales. |
| `blocked` | Null u objeto con `type`, `rule`, `reason`, `ek_code`, `context`. |
| `pending_reason` | Cadena o null, como `evaluation_deferred`. |

El debug predeterminado elimina operandos y contextos de condiciones. El contexto de bloqueo suele estar vacío; los diagnósticos de expiración pueden conservar determinados timestamps y límites operativos. `DebugPayloadBuilder(includeContext: true)` habilita expresamente más detalles para herramientas de confianza. [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) describe los límites relacionados de diagnóstico.

## Tamaño y fallos

| Payload | Tamaño máximo codificado |
|---|---|
| Nodo | 65.536 bytes (64 KiB) |
| Terminal | 131.072 bytes (128 KiB) |

El core cuenta los bytes de `json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`. Se acepta la igualdad con el límite; un resultado mayor lanza `PayloadTooLargeException`. El motor comprueba de nuevo después de los hooks de salida y la extensión debug, por lo que sus datos también cuentan. Rechaza el payload en lugar de truncarlo.

Son límites del payload de presentación, no de un envelope HTTP completo. La política de idioma, una revisión de grafo incompatible con la sesión o un output de extensión inválido también pueden impedir su construcción. [Configuración, valores por defecto y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/) y la [referencia de endpoints HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) desarrollan sus propios límites envolventes.
