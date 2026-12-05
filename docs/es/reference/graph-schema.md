---
title: "Esquema de definición de grafos"
description: "Consulta los formatos plano y anidado, los campos de cada entidad, las referencias, los valores por defecto y la validación."
---

Una definición de grafo describe los nodos que puede visitar tu aplicación, las aristas que puede elegir, sus condiciones y la presentación que se devuelve en cada nodo. `SchemaImporter::importJson(array $schema): Graph` admite las dos representaciones siguientes. Recibe datos ya decodificados, incluido un array obtenido de un parser YAML.

La **representación plana** es el formato portable que emite `GraphSchemaExporter`. La **representación anidada** agrupa la presentación y las reglas con su nodo o arista. Elige una representación por documento. [Definiciones de grafos en JSON y YAML](https://docs.execkernel.org/es/graphs/json-yaml/) desarrolla la carga; esta página recoge el contrato de campos.

## Representación y pertenencia de los registros

| Parte | Definición plana | Definición anidada |
|---|---|---|
| Identidad y configuración del grafo | Campos superiores como `graph_code` y `root_node_id` | Objeto `graph`, con `code` y `startNode` |
| Nodos y aristas | Colecciones superiores `nodes` y `edges` | Colecciones superiores `nodes` y `edges` |
| Presentación del nodo | Registros superiores de `metadata`, con `node_id` y `lang` | `nodes[].metadata`, con un mapa por idioma para cada campo de presentación |
| Presentación de la arista | Registros superiores de `labels`, con `edge_id` | `edges[].labels` |
| Condiciones de la arista | `conditions` superior: `edge_id`, `rule`, `params` | `edges[].rules`: nombre para la factoría y operandos en el mismo objeto |
| Resultados terminales | `outputs` superior, con `node_id` | `terminals` superior, con `nodeId`; cada registro es un output |
| Suscripciones webhook | `webhooks` superior, del nodo o de la arista | `graph.webhooks` o `webhooks` superior, además de los del nodo y la arista |

La presencia de la clave superior `graph` selecciona el importador anidado. Combinarla con `graph_code`, `graph_id`, `root_node_id`, sus aliases camelCase, `labels`, `metadata`, `metadatas`, `conditions` u `outputs` en el nivel superior se rechaza como `mixed_schema_representations`. Anidar un campo no hace intercambiables ambas representaciones.

Las tablas describen los campos que participan en el contrato del grafo. No utilices claves desconocidas como almacenamiento: un importador puede ignorarlas y la exportación sólo conserva los datos representados en el grafo. Los datos de presentación propios de tu aplicación corresponden a los campos `extras` declarados.

## Campos del grafo plano

Las colecciones siguientes contienen registros de entidades. En JSON se escriben como arrays. Los IDs son enteros dentro del rango de PHP, incluidos cero y valores negativos; los números entre comillas son cadenas y no se aceptan como IDs.

| Campo | Tipo y valor por defecto | Contrato |
|---|---|---|
| `graph_code` | Cadena con contenido | Identidad canónica del grafo. Si falta o es null, se requiere `graph_id` entero y su representación como cadena se convierte en el código. |
| `graph_id` | Entero o null; null por defecto | Identidad opcional de compatibilidad. Si existen ambos, no sustituye al código canónico. |
| `root_node_id` | Entero obligatorio | ID del único nodo inicial. Debe existir y no ser terminal. |
| `nodes` | Array obligatorio | Colección no vacía de nodos. |
| `edges` | Array obligatorio | Conexiones dirigidas. Las restricciones estructurales se aplican también en validación flexible. |
| `metadata`, `labels`, `conditions`, `outputs` | Arrays; `[]` por defecto | Registros asociados descritos más abajo. En esta ruta de carga, una colección explícitamente null también adopta el valor vacío. |
| `default_lang` | Cadena no vacía o null; null por defecto | Idioma preferido como alternativa de presentación. |
| `allowed_langs` | Array de cadenas no vacías; `[]` por defecto | Idiomas que el grafo permite solicitar a tu aplicación. Una lista vacía no añade una restricción propia del grafo. |
| `graph_version` | Cadena o null; null por defecto | Revisión del grafo, normalmente `MAJOR.MINOR.PATCH` numérico. La compatibilidad se comprueba por separado de la estructura. |
| `dsl_version`, `schema_version` | Cadenas o null; null por defecto | Versiones del modelo en formato numérico `MAJOR.MINOR` o `MAJOR.MINOR.PATCH`. |
| `webhooks` | Array; `[]` por defecto | Suscripciones del grafo. Véase [Contratos webhook y firmas](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/). |
| `strict_validation` | Booleano; false por defecto | Activa la validación estricta de presentación y reglas. `strict` es un alias. El documento no puede debilitar la validación estricta solicitada al importador. |

La normalización JSON también acepta `graphCode`, `graphId`, `rootNodeId`, `defaultLang`, `allowedLangs`, `graphVersion`, `dslVersion` y `schemaVersion`. Dos aliases del mismo campo deben tener exactamente el mismo valor y tipo. **La raíz tiene una restricción adicional:** declarar a la vez `root_node_id` y `rootNodeId` se rechaza aunque coincidan. La entrada directa de `ArrayGraphLoader` utiliza `root_node_id`; la normalización de aliases JSON es un paso separado.

### Nodos y aristas

| Registro | Campo | Tipo, valor por defecto y significado |
|---|---|---|
| Nodo | `id` | Entero obligatorio, único entre los nodos. |
| Nodo | `is_terminal` | Booleano; omitido o null significa false. Los enteros `0` y `1` se normalizan a booleanos. Alias JSON: `isTerminal`. |
| Nodo | `webhooks` | Array opcional de suscripciones de este nodo. |
| Arista | `id` | Entero obligatorio, único entre las aristas. Los IDs de nodo y arista tienen espacios de nombres separados. |
| Arista | `from`, `to` | IDs enteros obligatorios de los nodos. Aliases JSON: `fromNode`, `toNode`. |
| Arista | `webhooks` | Array opcional de suscripciones de esta arista. |

Todo nodo no terminal debe tener al menos una arista saliente; los terminales no tienen ninguna. Debe existir un terminal, todos los nodos deben ser alcanzables desde la raíz y cada nodo debe tener un camino estructural hasta un terminal. Las condiciones no se ejecutan para demostrar ese camino.

Se rechazan los bucles directos y las conexiones repetidas con el mismo par `from`/`to`, aunque tengan distintos IDs de arista. Pueden existir ciclos más largos si conservan un camino estructural a un terminal; la ejecución aplica además [protección frente a ciclos](https://docs.execkernel.org/es/execution/cycle-protection/). La raíz es explícita y puede tener aristas entrantes.

### Metadatos de nodo y etiquetas de arista

Los metadatos describen un nodo; una etiqueta describe el texto seleccionable de una arista. Su código de idioma debe cumplir `[a-z]{2}(-[A-Z]{2})?`, por ejemplo `en`, `es` o `pt-BR`.

| Colección | Campos | Presencia y restricciones |
|---|---|---|
| `metadata` | `node_id`, `lang`, `title` | Referencia entera, cadena de idioma y título con contenido, obligatorios. Alias JSON: `nodeId`. |
| `metadata` | `id` | Identificador entero opcional de persistencia. Los IDs que faltan se asignan localmente; la definición no tiene que suministrarlos. |
| `metadata` | `subtitle`, `description` | Cadena o null opcionales; null por defecto. |
| `metadata` | `extras` | Array declarativo o null opcional; null por defecto. |
| `labels` | `edge_id`, `lang`, `text` | Referencia entera, cadena de idioma y texto con contenido, obligatorios. Alias JSON: `edgeId`. |
| `labels` | `description`, `extras` | Cadena/null y array declarativo/null opcionales, respectivamente; null por defecto. |

Cada par nodo/idioma y arista/idioma debe ser único. Los metadatos y las etiquetas deben referenciar entidades existentes. La validación estricta exige además metadatos para todos los nodos y una etiqueta para cada arista en `default_lang`; también contrasta sus idiomas con `allowed_langs` cuando la lista no está vacía.

`extras` admite arrays anidados, valores escalares y null. No admite objetos PHP, recursos ni referencias recursivas. Estas reglas sobre datos del grafo son distintas de la política del contexto de sesión. [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) explica cómo utiliza tu aplicación esta presentación.

### Condiciones

| Campo | Tipo y presencia | Significado |
|---|---|---|
| `edge_id` | Entero obligatorio | Arista existente a la que se aplica la condición. Alias JSON: `edgeId`. |
| `rule` | Cadena no vacía obligatoria | Nombre de regla del evaluador, como `context_value`. |
| `params` | Array; por defecto `[]` si se omite o es `null` | Parámetros de la regla seleccionada, que valida sus operandos obligatorios. El loader plano también acepta una cadena JSON que se decodifique a un array; es preferible utilizar datos estructurados. |
| `version` | Cadena o null opcional | Versión de la regla. Si se declara, debe ser `MAJOR.MINOR.PATCH` numérico; la compatibilidad de las reglas integradas acepta actualmente la versión mayor 1. |

Varias condiciones de una arista forman una conjunción ordenada. El grafo admite como máximo **32 condiciones por arista**. El `edge_id` de la condición la asocia a la elección actual; un ID dentro de `params` puede referirse a otro nodo o a una arista anterior.

Este es un registro de condición completo:

```json
{
  "edge_id": 10,
  "rule": "context_value",
  "params": {"key": "ready", "operator": "==", "value": true}
}
```

El registro exige el booleano `ready: true` en el contexto de sesión. No asigna ese valor al contexto. [Reglas integradas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/) recoge los tipos, la semántica de los operadores y la distinción entre nombres del evaluador y aliases de la factoría.

En la forma de compatibilidad del loader plano, `time_condition` se convierte en `time`, y `operator: "between"` puede construir `target` con las cadenas `from`/`to` si falta `target`. Esta conversión ocurre al construir el grafo, después de la validación; utiliza `rule: "time"` y `params.target` canónicos en importaciones estrictas.

### Outputs terminales

| Campo | Tipo y presencia | Significado |
|---|---|---|
| `node_id` | Entero obligatorio | Nodo terminal existente. Alias JSON: `nodeId`. |
| `type` | Cadena no vacía obligatoria | Tipo integrado `content`, `url`, `redirect`, `mixed`, o un tipo registrado. |
| `content` | Cadena o null; null por defecto | Obligatorio y no vacío para `content` y `mixed`. |
| `url` | Cadena o null; null por defecto | Obligatorio y no vacío para `url`, `redirect` y `mixed`. El validador integrado no impone una política de esquemas de URL. |
| `label` | Cadena o null; null por defecto | Texto opcional de la acción; si se declara una cadena, debe tener contenido. |
| `open_behavior` | Cadena o null; null por defecto | Preferencia de apertura definida por la aplicación. Alias JSON: `openBehavior`; no existe un enum integrado. |
| `lang` | Cadena o null; null por defecto | Null significa independiente del idioma. Este campo no utiliza la validación de idioma de metadatos y etiquetas. |

Un terminal puede tener cero o varios outputs. Los registros de output repetidos no se consideran metadatos duplicados; su orden tiene significado. No ofrecen un contenedor `extras` arbitrario. Registrar un tipo nuevo aporta un validador, mientras el `TerminalOutput` estándar sigue almacenando los campos anteriores. [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/) describe los datos devueltos y los hooks de extensión.

## Representación anidada

El formato anidado conserva `nodes`, `edges` y el `terminals` opcional en el nivel superior. `nodes` es obligatorio; `edges` o `terminals` omitidos/null se convierten en arrays vacíos antes de la validación estructural.

| Ubicación | Campos admitidos y valores por defecto |
|---|---|
| `graph` | `code` no vacío obligatorio; `startNode` entero obligatorio. `start_node` se rechaza expresamente. |
| Identidad en `graph` | `id` entero opcional, con aliases `graph_id`/`graphId`; null por defecto. |
| Idioma en `graph` | `defaultLang`/`default_lang` (cadena o null, null por defecto), `allowedLangs`/`allowed_langs` (array de cadenas, `[]` por defecto). Sigue aplicándose la validación estricta de presentación. |
| Versiones en `graph` | `version`/`graph_version`/`graphVersion`; `dsl_version`/`dslVersion`; `schema_version`/`schemaVersion`. Las versiones DSL/schema también pueden estar en el nivel superior; las declaraciones duplicadas deben coincidir exactamente. |
| Anotaciones de importación en `graph` | `tags`/`versionTags`/`version_tags`: cadena o array, normalizado a valores únicos en minúsculas `stable`, `draft`, `deprecated`. Los valores desconocidos se rechazan en modo estricto y se ignoran en modo flexible. El alias antiguo `status` genera una advertencia de deprecación. Los tags no se conservan como campo de `Graph`. |
| Suscripciones del grafo | `graph.webhooks` o `webhooks` superior; si existen ambos, deben coincidir. |
| `nodes[]` | `id` entero obligatorio; el `type` opcional es exactamente `decision` o `terminal`. Sin él, el nodo es de decisión salvo que aparezca en `terminals`. |
| `nodes[].metadata` | Objeto opcional con `title`, `subtitle`, `description` (alias `desc`) y `extras`, cada uno como mapa por idioma. Todo idioma representado necesita un título con contenido. |
| `edges[]` | `id`, `from`, `to` enteros obligatorios; arrays opcionales `labels`, `rules` y `webhooks`. |
| `edges[].labels[]` | `lang` y `text` obligatorios; `description` y `extras` opcionales. La arista aporta `edge_id`; un `edge_id`/`edgeId` explícito debe coincidir. |
| `edges[].rules[]` | Registro de `RuleFactory`: `type` o `rule`, con los operandos al mismo nivel. No es el registro plano `rule`/`params`. |
| `terminals[]` | Un output: `nodeId` entero, `type` y los campos de output anteriores; acepta `openBehavior`. Marca un nodo existente como terminal, salvo que su tipo explícito sea `decision`, lo que supone una contradicción. |

Si se declaran los flags `is_terminal`/`isTerminal` en un nodo anidado, deben coincidir exactamente con el tipo derivado de `type` y `terminals`; no son otra forma independiente de marcarlo como terminal. Sigue disponible `webhooks` en el nodo.

Una arista anidada puede usar además `time_rules`/`timeRules`/`time` o `authz`/`authz_rules`/`authzRules`/`authzPolicies`. Cada grupo acepta un objeto o una lista. Si falta el tipo de regla, se utiliza respectivamente `time_window` o `authz_policy`; se añaden después de `rules`. Normalizar una política de autorización no registra un evaluador de autorización: sigue siendo necesaria la extensión correspondiente.

### Definiciones equivalentes y una mezcla rechazada

Los archivos completos [flat.json](../../examples/reference/graph-schema/flat.json) y [nested.json](../../examples/reference/graph-schema/nested.json) describen la misma elección de confirmación: raíz `1`, arista `10`, terminal `2` y condición booleana `ready`. Ambos importan el mismo grafo, con metadatos en inglés, una etiqueta y contenido terminal.

Estos fragmentos muestran los distintos campos de identidad:

```json
{"graph_code": "reference-confirmation", "root_node_id": 1}
```

```json
{"graph": {"code": "reference-confirmation", "startNode": 1}}
```

Cada fragmento pertenece a su archivo completo correspondiente. Añadir `"root_node_id": 1` junto a `graph` en el archivo anidado es inválido, aunque nombre la misma raíz. La importación lanza `ImporterMalformedSchemaException`, `EK-IMPORT-005`, con motivo `mixed_schema_representations` y campo `root_node_id`.

## Validación, versiones y diagnósticos

Las comprobaciones estructurales se aplican siempre. La validación flexible no permite referencias ausentes, IDs duplicados, registros de presentación mal formados ni una topología inutilizable. Puede informar como advertencias sobre tipos de regla desconocidos, parámetros inválidos o combinaciones de condiciones cuya imposibilidad se puede demostrar; la validación estricta los rechaza. La ejecución sigue validando los contratos de las reglas.

`strict_validation` controla la validación del grafo. `CompatibilityMode::STRICT` es otra configuración del importador: exige las versiones de grafo, DSL y schema, y rechaza las advertencias de compatibilidad. Consulta la [matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/) para ver las versiones exactas admitidas. `SchemaImporter::warnings()` devuelve las advertencias de importación y se reinicia en cada importación; los avisos de deprecación utilizan `EK-WARN-033`.

| Problema | Diagnóstico útil |
|---|---|
| Mezcla de formatos o aliases anidados contradictorios | `EK-IMPORT-005`, con `reason` y `field` |
| JSON inválido o aliases JSON contradictorios | `ImporterParseException`, `EK-LOADER-004` |
| Arista que apunta a un nodo ausente | Código de referencia subyacente `EK-GRAPH-010`; la ruta plana lo envuelve en `EK-SEC-LOD-001` y conserva `validation_ek_code` |
| Parámetro de condición inválido en carga estricta | Código de condición de grafo `EK-GRAPH-040`, con contexto del error del parámetro; la ruta plana puede envolverlo como arriba |
| Versión no admitida | Excepción de compatibilidad, independiente de la validación estricta de presentación |

En el ejemplo plano completo, sustituir el destino de la arista `10` por `99` produce `from: 1`, `to: 99` y `validation_ek_code: "EK-GRAPH-010"` en el contexto del error. [Validación de grafos y diagnósticos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) explica cómo utilizar esas coordenadas para corregirlo; [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) recoge los contratos de error que lo rodean.
