---
title: "Esquema de definición de grafos"
description: "Consulta los formatos plano y anidado de grafos, los campos de sus entidades, referencias, valores predeterminados y reglas de validación."
---

La definición plana es la representación JSON canónica que genera `GraphSchemaExporter`. Para aprender a crearla, consulta [Definir grafos](https://docs.execkernel.org/es/guides/defining-graphs/). La [representación anidada](#representación-anidada) es un formato de entrada alternativo.

Los campos desconocidos pueden ignorarse y no se conservan al exportar. Utiliza el campo declarado `extras` para datos de tu aplicación.

## Campos del grafo plano

Descarga el [ejemplo plano completo](https://docs.execkernel.org/examples/reference/graph-schema/flat.json) de un grafo de confirmación.

Las colecciones son arrays JSON de registros de entidades. Los identificadores son enteros del rango de PHP (incluidos cero y valores negativos), nunca números entre comillas.

| Campo | Tipo y valor predeterminado | Contrato |
|---|---|---|
| `graph_code` | Cadena no vacía ni compuesta solo por espacios | Identidad canónica del grafo. Si falta o es null, se requiere un `graph_id` entero y su representación como cadena pasa a ser el código. |
| `graph_id` | Entero o null; valor predeterminado null | Identidad de compatibilidad opcional. No sustituye al código canónico cuando ambos existen. |
| `root_node_id` | Entero obligatorio | ID del único nodo inicial. Debe existir y no ser terminal. |
| `nodes` | Array obligatorio | Colección de nodos no vacía. |
| `edges` | Array obligatorio | Conexiones dirigidas. Las reglas estructurales siguientes se aplican incluso con validación flexible. |
| `metadata`, `labels`, `conditions`, `outputs` | Arrays; valor predeterminado `[]` | Registros asociados, descritos más abajo. Una colección explícitamente null toma el mismo valor vacío predeterminado en esta vía de carga. |
| `default_lang` | Cadena no vacía o null; valor predeterminado null | Idioma de presentación alternativo preferido. |
| `allowed_langs` | Array de cadenas no vacías; valor predeterminado `[]` | Idiomas que el grafo permite solicitar a tu aplicación. Una lista vacía no añade restricciones específicas del grafo. |
| `graph_version` | Cadena o null; valor predeterminado null | Revisión del grafo, normalmente en formato numérico `MAJOR.MINOR.PATCH`. La validación de compatibilidad la comprueba por separado de la estructura del grafo. |
| `dsl_version`, `schema_version` | Cadenas o null; valor predeterminado null | Versiones del modelo en formato numérico `MAJOR.MINOR` o `MAJOR.MINOR.PATCH`. |
| `webhooks` | Array; valor predeterminado `[]` | Suscripciones en el ámbito del grafo. Consulta [Contratos y firmas de webhooks](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/). |
| `strict_validation` | Booleano; valor predeterminado false | Habilita la validación estricta de presentación y reglas. El documento no puede relajar la validación estricta establecida por quien realiza la llamada. |

### Nodos y aristas

| Registro | Campo | Tipo, valor predeterminado y significado |
|---|---|---|
| Nodo | `id` | Entero obligatorio, único entre los nodos. |
| Nodo | `is_terminal` | Booleano; si se omite o es null significa false. Los enteros `0` y `1` se normalizan a booleanos. |
| Nodo | `webhooks` | Array opcional de suscripciones de este nodo. |
| Arista | `id` | Entero obligatorio, único entre las aristas. Los ID de nodos y aristas tienen espacios de nombres separados. |
| Arista | `from`, `to` | ID de nodo enteros obligatorios. |
| Arista | `webhooks` | Array opcional de suscripciones de esta arista. |

Cada nodo no terminal debe tener al menos una arista saliente; los terminales no tienen ninguna. Un grafo debe tener un terminal, todos sus nodos deben ser alcanzables desde la raíz y cada nodo debe tener un camino estructural hasta un terminal. No se ejecutan las condiciones para demostrar que existe ese camino.

Se rechazan los bucles sobre un mismo nodo y las conexiones repetidas con el mismo par `from`/`to`, aunque sus ID de arista sean distintos. Son posibles ciclos más largos mientras se conserve el camino estructural hasta un terminal; durante la ejecución se aplica además la [protección frente a ciclos](https://docs.execkernel.org/es/guides/cycles/). La raíz es explícita y puede tener aristas entrantes.

### Metadatos de nodos y etiquetas de aristas

Los códigos de idioma de metadatos y etiquetas coinciden con `[a-z]{2}(-[A-Z]{2})?`, p. ej., `en`, `es`, `pt-BR`.

| Colección | Campos | Presencia y restricciones |
|---|---|---|
| `metadata` | `node_id`, `lang`, `title` | Referencia entera obligatoria, cadena de idioma y título no vacío ni compuesto solo por espacios. |
| `metadata` | `id` | Identificador entero de persistencia opcional. Los ID ausentes se asignan localmente; tu definición no necesita proporcionarlos. |
| `metadata` | `subtitle`, `description` | Cadena opcional o null; valor predeterminado null. |
| `metadata` | `extras` | Array declarativo opcional o null; valor predeterminado null. |
| `labels` | `edge_id`, `lang`, `text` | Referencia entera obligatoria, cadena de idioma y texto no vacío ni compuesto solo por espacios. |
| `labels` | `description`, `extras` | Cadena o null y array declarativo o null, respectivamente, opcionales; valor predeterminado null. |

Cada par nodo/idioma y arista/idioma debe ser único. Los metadatos y etiquetas deben hacer referencia a entidades existentes. La validación estricta requiere además metadatos de cada nodo y una etiqueta de cada arista en `default_lang`; comprueba los idiomas declarados en los metadatos y etiquetas frente a un `allowed_langs` no vacío.

`extras` puede contener arrays anidados, valores escalares y null. No puede contener objetos PHP, recursos ni referencias recursivas. Estas reglas de datos del grafo son distintas de la política de contexto de sesión. Consulta [Títulos, etiquetas e idiomas](https://docs.execkernel.org/es/guides/defining-graphs/) para saber cómo utiliza tu aplicación estos datos de presentación.

### Condiciones

| Campo | Tipo y obligatoriedad | Significado |
|---|---|---|
| `edge_id` | Entero obligatorio | Arista existente a la que se aplica la condición. |
| `rule` | Cadena no vacía obligatoria | Nombre de regla del evaluador, como `context_value`. |
| `params` | Array; valor predeterminado `[]` si se omite o es `null` | Parámetros con nombre de la regla seleccionada, que valida los operandos obligatorios. |
| `version` | Cadena opcional o null | Versión de la regla. Si se proporciona, debe tener formato numérico `MAJOR.MINOR.PATCH`; actualmente la compatibilidad de las reglas integradas admite la versión mayor 1. |

Varias condiciones en una arista forman una conjunción ordenada. El grafo permite un máximo de **32 condiciones por arista**. El `edge_id` de una condición la vincula a la elección actual; un ID dentro de `params` puede hacer referencia a otro nodo o a una arista anterior.

Un registro de condición completo es:

```json
{
  "edge_id": 10,
  "rule": "context_value",
  "params": {"key": "ready", "operator": "==", "value": true}
}
```

Este registro requiere el booleano `ready: true` en el contexto de la sesión. No asigna ese valor al contexto. [Reglas integradas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/) recoge los tipos de parámetros, la semántica de los operadores y la importante distinción entre nombres del evaluador y alias del factory.

### Salidas terminales

| Campo | Tipo y obligatoriedad | Significado |
|---|---|---|
| `node_id` | Entero obligatorio | Nodo terminal existente. |
| `type` | Cadena no vacía obligatoria | Tipo integrado `content`, `url`, `redirect`, `mixed` o un tipo de salida registrado. |
| `content` | Cadena o null; valor predeterminado null | Obligatorio y no vacío para `content` y `mixed`. |
| `url` | Cadena o null; valor predeterminado null | Obligatorio y no vacío para `url`, `redirect` y `mixed`. El validador integrado no impone una política de esquemas de URL. |
| `label` | Cadena o null; valor predeterminado null | Texto opcional de la acción; si se proporciona una cadena, no puede estar vacía ni contener solo espacios. |
| `open_behavior` | Cadena o null; valor predeterminado null | Preferencia de apertura definida por la aplicación; no hay una enumeración integrada. |
| `lang` | Cadena o null; valor predeterminado null | Null significa independiente del idioma. Este campo no utiliza la validación de idioma de los metadatos y las etiquetas. |

Un terminal puede tener cero o varias salidas. Los registros de salida repetidos no se tratan como metadatos duplicados; su orden tiene significado. Los registros de salida no proporcionan un contenedor `extras` arbitrario. Registrar un tipo de salida nuevo proporciona un validador, mientras que `TerminalOutput` sigue almacenando los campos anteriores. [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/) describe los datos devueltos y los hooks de extensión.

## Validación, versiones y diagnósticos

Siempre se aplican las comprobaciones estructurales. La validación flexible no permite referencias ausentes, ID duplicados, registros de presentación mal formados ni una topología inutilizable. Puede informar como advertencias de tipos de regla desconocidos, parámetros de regla no válidos o combinaciones de condiciones cuya imposibilidad se puede demostrar; la validación estricta los rechaza. La ejecución sigue validando los contratos de las reglas.

`strict_validation` controla la validación del grafo. `CompatibilityMode::STRICT` es un parámetro independiente del importador: exige las versiones del grafo, DSL y esquema, y rechaza las advertencias de compatibilidad. Consulta la [matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/) para conocer las versiones admitidas. Las advertencias de importación están disponibles mediante `SchemaImporter::warnings()` y se reinician en cada importación; los avisos de obsolescencia utilizan `EK-WARN-033`.

| Problema | Diagnóstico útil |
|---|---|
| Mezcla de formatos plano/anidado o alias anidados en conflicto | `EK-IMPORT-005` junto con `reason` y `field` |
| JSON no válido o alias JSON en conflicto | `ImporterParseException`, `EK-LOADER-004` |
| La arista apunta a un nodo inexistente | Código de referencia subyacente `EK-GRAPH-010`; la vía de carga plana lo envuelve en `EK-SEC-LOD-001` y conserva `validation_ek_code` |
| Parámetro de condición no válido en carga estricta | Código de condición del grafo `EK-GRAPH-040`, con el contexto del error de parámetro; la vía plana puede envolverlo como se indica arriba |
| Versión no admitida | Excepción de compatibilidad de versiones; independiente del modo estricto de presentación |

Ejemplo de diagnóstico: cambiar el destino de la arista 10 a 99 produce `from: 1`, `to: 99`, `validation_ek_code: "EK-GRAPH-010"`. Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

## Representación y ubicación de los registros

| Parte | Definición plana | Definición anidada |
|---|---|---|
| Identidad y configuración del grafo | Campos de primer nivel como `graph_code` y `root_node_id` | Objeto `graph`, con `code` y `startNode` |
| Nodos y aristas | Colecciones de primer nivel `nodes` y `edges` | Colecciones de primer nivel `nodes` y `edges` |
| Presentación del nodo | Registros `metadata` de primer nivel, cada uno con `node_id` y `lang` | `nodes[].metadata`, con un mapa por idioma para cada campo de presentación |
| Presentación de la arista | Registros `labels` de primer nivel, cada uno con `edge_id` | `edges[].labels` |
| Condiciones de arista | `conditions` de primer nivel: `edge_id`, `rule`, `params` | `edges[].rules`: nombre de regla del factory y operandos en el mismo objeto |
| Resultados terminales | `outputs` de primer nivel, cada uno con `node_id` | `terminals` de primer nivel, cada uno con `nodeId`; cada registro es una salida |
| Suscripciones de webhooks | `webhooks` de primer nivel, de nodo o de arista | `graph.webhooks` o `webhooks` de primer nivel, más `webhooks` de nodo y arista |

La presencia de la clave `graph` de primer nivel selecciona el importador anidado. Combinarla con `graph_code`, `graph_id`, `root_node_id` de primer nivel, sus alias camelCase, `labels`, `metadata`, `metadatas`, `conditions` o `outputs` se rechaza como `mixed_schema_representations`. Anidar un campo no hace que las formas plana y anidada sean intercambiables.

## Representación anidada

El formato anidado conserva `nodes` y `edges` de primer nivel y `terminals` opcional. `nodes` es obligatorio; `edges` o `terminals` omitidos o null se convierten en arrays vacíos antes de la validación estructural.

| Ubicación | Campos admitidos y valores predeterminados |
|---|---|
| `graph` | `code` no vacío obligatorio; `startNode` entero obligatorio. `start_node` se rechaza explícitamente. |
| Identidad de `graph` | Entero `id` opcional, con los alias `graph_id`/`graphId`; valor predeterminado null. |
| Idioma de `graph` | `defaultLang`/`default_lang` (cadena o null, valor predeterminado null), `allowedLangs`/`allowed_langs` (array de cadenas, valor predeterminado `[]`). Sigue aplicándose la validación estricta de presentación. |
| Versiones de `graph` | `version`/`graph_version`/`graphVersion`; `dsl_version`/`dslVersion`; `schema_version`/`schemaVersion`. Las versiones de DSL/esquema también pueden estar en el primer nivel; los duplicados deben coincidir exactamente. |
| Anotaciones de importación de `graph` | `tags`/`versionTags`/`version_tags`: cadena o array, normalizado a valores únicos en minúsculas `stable`, `draft`, `deprecated`. Los valores desconocidos se rechazan en modo estricto y se ignoran en modo flexible. Las etiquetas no se conservan como campo de `Graph`. |
| Suscripciones del grafo | `graph.webhooks` o `webhooks` de primer nivel; si existen ambos, deben coincidir. |
| `nodes[]` | `id` entero obligatorio; `type` opcional es exactamente `decision` o `terminal`. Sin él, un nodo es de decisión salvo que `terminals` lo identifique. |
| `nodes[].metadata` | Objeto opcional que contiene `title`, `subtitle`, `description` (alias `desc`) y `extras`, cada uno organizado por idioma. Cada idioma representado necesita un título no vacío ni compuesto solo por espacios. |
| `edges[]` | `id`, `from`, `to` enteros obligatorios; arrays `labels`, `rules` y `webhooks` opcionales. |
| `edges[].labels[]` | `lang`, `text`, `description` y `extras` opcionales estos dos últimos. La arista proporciona `edge_id`; un `edge_id`/`edgeId` explícito debe coincidir. |
| `edges[].rules[]` | Registro de `RuleFactory`: `type` o `rule`, con los operandos junto a él. No es el registro plano `rule`/`params`. |
| `terminals[]` | Una salida: `nodeId` entero, `type` y los campos de salida anteriores; se admite `openBehavior`. Un nodo existente se marca como terminal salvo que su tipo explícito sea `decision`, lo que supone una contradicción. |

Los indicadores de nodo anidado `is_terminal`/`isTerminal`, cuando se proporcionan, deben coincidir exactamente con el tipo derivado de `type` y `terminals`; no son una forma independiente de marcar un terminal anidado. El campo `webhooks` del nodo sigue estando disponible.

Una arista anidada puede utilizar además `time_rules`/`timeRules`/`time` o `authz`/`authz_rules`/`authzRules`/`authzPolicies`. Cada uno admite un objeto o una lista. Los tipos de regla ausentes toman respectivamente los valores `time_window` y `authz_policy`; estas reglas se añaden después de `rules`. Normalizar políticas de autorización no registra un evaluador de autorización: sigue siendo necesaria una extensión adecuada.

### Definiciones equivalentes y una mezcla rechazada

Definiciones completas equivalentes: [flat.json](https://docs.execkernel.org/examples/reference/graph-schema/flat.json) y [nested.json](https://docs.execkernel.org/examples/reference/graph-schema/nested.json). Ambas utilizan la raíz 1, la arista 10, el terminal 2 y una condición booleana `ready`.

Campos de identidad (fragmentos):

```json
{"graph_code": "reference-confirmation", "root_node_id": 1}
```

```json
{"graph": {"code": "reference-confirmation", "startNode": 1}}
```

Añadir `root_node_id` junto al objeto anidado `graph` produce `ImporterMalformedSchemaException` (`EK-IMPORT-005`), motivo `mixed_schema_representations`, campo `root_node_id`, aunque los ID coincidan.

## Alias y formas anteriores admitidos

### Alias del JSON plano

La normalización JSON también admite `graphCode`, `graphId`, `rootNodeId`, `defaultLang`, `allowedLangs`, `graphVersion`, `dslVersion` y `schemaVersion`. Dos alias del mismo campo deben tener valores y tipos exactamente iguales. **La raíz es más estricta:** proporcionar tanto `root_node_id` como `rootNodeId` se rechaza aunque coincidan. La entrada directa de `ArrayGraphLoader` utiliza `root_node_id`; la normalización de alias JSON es un paso independiente.

| Campo canónico | Alternativa admitida |
|---|---|
| `strict_validation` | `strict` |
| `nodes[].is_terminal` | `isTerminal` |
| `edges[].from`, `edges[].to` | `fromNode`, `toNode` |
| `metadata[].node_id`, `outputs[].node_id` | `nodeId` |
| `labels[].edge_id`, `conditions[].edge_id` | `edgeId` |
| `outputs[].open_behavior` | `openBehavior` |

El cargador plano también admite una cadena JSON en `params` que se decodifique como array. Utiliza preferentemente el array estructurado.

### Condición temporal anterior

En la forma de compatibilidad del cargador plano, `time_condition` se convierte en `time` y `operator: "between"` puede construir `target` a partir de las cadenas `from`/`to` cuando falta `target`. Esta conversión ocurre durante la construcción, después de la validación; utiliza los campos canónicos `rule: "time"` y `params.target` para las importaciones estrictas.

En la representación anidada, el antiguo `status` es un alias de las anotaciones de importación (`tags`) y emite una advertencia de obsolescencia.
