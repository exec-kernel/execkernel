---
title: "Referencia de sintaxis de FlowDSL"
description: "Consulta los tokens de FlowDSL, las declaraciones, formas de condición, campos de salida y diagnósticos de análisis sintáctico."
---

`FlowDslParser::parse(string $source): array` devuelve la definición plana; `SchemaImporter::importDsl(string $code): Graph` además valida y construye el grafo. `NAME`, `INT`, `STRING` y `VALUE` indican las categorías de tokens que se utilizan a continuación. Consulta [Construir grafos](https://docs.execkernel.org/es/guides/building-graphs/) para ver un ejemplo introductorio completo.

## Declaraciones del documento y del grafo

Un documento contiene exactamente un `flow NAME { ... }` y ninguna entrada posterior. Cada declaración en el ámbito del flujo puede aparecer una vez. Su orden es flexible.

| Declaración dentro de `flow` | Campo plano / efecto | Valor predeterminado o restricción |
|---|---|---|
| `graph_id INT` | `graph_id` | Omitir para null. |
| `lang NAME, NAME` | `allowed_langs` | Omitir para `[]`. Al menos un nombre cuando se declara. |
| `default_lang NAME` | `default_lang` | Si se omite, primer idioma declarado o null. |
| `default_lang null` | Idioma predeterminado explícitamente null | Mantiene el valor predeterminado sin establecer, incluso cuando existe `lang`. |
| `version NAME` | `graph_version` | Opcional. Sigue aplicándose la compatibilidad de versiones de grafos. |
| `dsl_version NAME`, `schema_version NAME` | Versión del modelo correspondiente | Opcional. |
| `tags [VALUE, ...]` | Anotaciones de importación | Cada valor debe ser exactamente `"stable"`, `"draft"` o `"deprecated"`. |
| `nodes { ... }` | Declaraciones de nodos | Obligatorio, incluido exactamente un indicador `root`. |
| `edges { ... }` | Declaraciones de aristas | Obligatorio, incluso al comprobar un fragmento que por lo demás esté incompleto. |
| `terminals { ... }` | Marcado de terminales y salidas | Opcional. |
| `webhooks VALUE` | Suscripciones del grafo | Sintácticamente se requiere un valor de array/mapa; la validación de suscripciones comprueba después su estructura. |

`description` y `default_context` en el ámbito del flujo no se admiten explícitamente. Los demás campos de flujo desconocidos también son errores. Tu aplicación proporciona el contexto al utilizar el motor.

Las etiquetas se comprueban al importar y pueden producir advertencias de obsolescencia. No son un campo almacenado de `Graph` y no se reconstruyen al exportar.

## Tokens, valores y separadores

| Categoría | Forma admitida |
|---|---|
| Palabra clave | Palabras sensibles a mayúsculas y minúsculas como `flow`, `nodes`, `meta` y `when`. El cuerpo de TimeDSL tiene sus propias reglas de palabras clave. |
| `NAME` | Un átomo sin comillas o una cadena entre comillas dobles. Utiliza comillas cuando haya espacios o caracteres delimitadores en códigos de grafos, nombres de reglas, claves de mapas o nombres de idiomas. |
| `STRING` | Cadena JSON entre comillas dobles, incluidos los escapes JSON como `\n`, `\"` y los escapes Unicode. Las comillas simples no delimitan cadenas. |
| `INT` | Entero decimal con signo, sin signo más inicial ni ceros iniciales redundantes; dentro del rango de enteros de PHP. Los ID no pueden estar entre comillas ni ser fraccionarios. |
| `VALUE` numérico | Entero o número de coma flotante finito al estilo JSON, incluida la notación exponencial. Se rechazan los literales enteros fuera de rango y los números no finitos. |
| Otros `VALUE` escalares | Una cadena entre comillas, `true`, `false` o `null`. Los nombres sin comillas no son valores de cadena generales. |
| `VALUE` de tipo array | `[VALUE, VALUE]`; se admite `[]`. Sin coma final. |
| `VALUE` de tipo mapa | `{NAME: VALUE, NAME: VALUE}`; se admite `{}`. Las claves pueden estar entre comillas; se rechazan las claves duplicadas. |
| Comentarios | `//` hasta el final de la línea y comentarios de bloque `/* ... */`. |
| Espacios en blanco | Los espacios y saltos de línea separan tokens; la sangría no crea estructura. |

El analizador léxico reconoce `->`, `==`, `!=`, `>=`, `<=`, llaves, corchetes, coma, dos puntos, punto y coma, `=`, `<` y `>`. Reconocer un token no lo hace válido en todas las producciones: un solo `=` no es un operador de comparación de contexto.

Los puntos y coma opcionales siguen a los campos del flujo o a los campos dentro de los cuerpos de nodos, aristas, metadatos, etiquetas, condiciones y salidas. No terminan declaraciones individuales de nodos, aristas, terminales o salidas dentro de las colecciones. Los valores anidados utilizan comas; la profundidad máxima de análisis de valores es 64.

## Nodos y metadatos

La producción de nodo es `node INT [root] [terminal] [{ ... }]`. Los corchetes indican aquí sintaxis opcional; no los escribas. Cada indicador puede aparecer una vez y su orden puede invertirse. La validación del grafo rechaza una raíz terminal.

El cuerpo de un nodo admite declaraciones `meta NAME { ... }` repetidas para idiomas distintos y como máximo un `webhooks VALUE`. Los ID de nodo deben ser únicos.

| Campo dentro de `meta LANGUAGE { ... }` | Sintaxis | Contrato |
|---|---|---|
| `id` | `INT` | ID de persistencia de metadatos opcional. |
| `title` | `STRING` | Obligatorio. La validación del grafo requiere texto no vacío ni compuesto solo por espacios. |
| `subtitle`, `description` | `STRING` o `null` | Opcional; valor predeterminado null. |
| `extras` | `VALUE` de tipo array/mapa o `null` | Opcional; valor predeterminado null. |

Los campos no pueden repetirse. Fragmento de nodo:

```text
node 1 root {
  meta en {
    title "Select a result"
    extras {"screen": "selection", "ratios": [1.0, 2]}
  }
}
```

El analizador añade `node_id: 1` y `lang: "en"`; `1.0` sigue siendo un float y `2` un entero.

## Aristas y etiquetas

Una arista siempre tiene un cuerpo, que puede estar vacío:

```text
edge 10: 1 -> 2 {}
```

El primer entero es el ID de arista; los dos siguientes son los ID de los nodos de origen y destino. Los ID de arista deben ser únicos. La validación del grafo comprueba la existencia de los extremos, los bucles sobre un mismo nodo y las conexiones repetidas.

El cuerpo de una arista admite `label`, `when` y como máximo una declaración `webhooks`. Las etiquetas utilizan:

```text
label en "Confirm" {
  description "Confirm the current selection."
  extras {"icon": "check"}
}
```

El cuerpo que sigue al texto de la etiqueta es opcional. Sus únicos campos son `description` (cadena/null) y `extras` (array/mapa/null). Cada arista puede tener una etiqueta por idioma. El analizador proporciona el `edge_id` de la etiqueta.

## Condiciones: forma completa y sintaxis abreviada admitida

Cada `when` añade condiciones a la arista que lo contiene. Las condiciones se combinan con AND en el orden declarado; no hay una producción general `or`.

| Forma dentro de una arista | Condición generada |
|---|---|
| `when condition NAME { params VALUE version STRING }` | `rule: NAME`, con el array/mapa de parámetros proporcionado y versión opcional. El campo `params` toma el valor predeterminado `[]`; `version` puede omitirse o ser null. |
| `when context_value NAME OP VALUE` | `context_value` con `key`, `operator` y `value`. |
| `when context_value NAME exists` | `context_value` con `operator: "exists"` y `value: null`. |
| `when context_value NAME not_exists` | Misma estructura con `operator: "not_exists"`. |
| `when visited_node INT` | `visited_node` con `nodeId: INT`; se aplica el valor predeterminado habitual de visita obligatoria. |
| `when rule STRING` | `custom_rule` con `handler: STRING`. Siguen aplicándose las dependencias de registro y ejecución. |
| `when time { ... }` | Una o varias condiciones temporales canónicas compiladas desde [TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/). |

La sintaxis abreviada de contexto admite exactamente `==`, `!=`, `>`, `<`, `>=`, `<=`, `in`, `not_in`, `exists` y `not_exists`. El operador no debe estar entre comillas. Los operadores de existencia no reciben operando; los demás requieren un `VALUE` tipado.

Ejemplo de sintaxis abreviada de contexto:

```text
when context_value tier in ["standard", "priority"]
```

Genera `{"rule":"context_value","params":{"key":"tier","operator":"in","value":["standard","priority"]}}` (pertenencia estricta).

Utiliza la forma completa para `contains`, `not_contains`, `selected_edge`, indicadores negativos de historial y otras combinaciones; no existe sintaxis abreviada para ellos.

```text
when condition context_value {
  params {"key": "name", "operator": "contains", "value": "x"}
  version "1.0.0"
}
```

La forma completa conserva su nombre de regla; no aplica los alias de `RuleFactory` del esquema anidado. Utiliza los nombres del evaluador de [Reglas integradas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/). Una extensión registrada puede utilizar su propio nombre de regla mediante la forma completa, según la configuración de registro y validación del cargador.

## Terminales y salidas

Dentro de `terminals`, escribe `terminal INT { output NAME { ... } ... }`. El nodo también debe estar declarado en `nodes`. Un bloque terminal marca ese nodo como terminal, aunque su declaración de nodo omitiera el indicador. Cada nodo puede tener un único bloque terminal; puede contener cero o varias salidas.

| Campo dentro de `output TYPE { ... }` | Sintaxis y significado |
|---|---|
| `lang` | Idioma `NAME` opcional. Omítelo para una salida independiente del idioma; aquí `null` sin comillas es un nombre, no un literal null. |
| `url`, `content`, `label`, `open_behavior` | `STRING` o `null` opcional, sujeto a la validación del tipo de salida seleccionado. |

Los campos de salida no pueden repetirse y los campos desconocidos se rechazan incluso cuando el tipo de salida está registrado.

Fragmento de terminal:

```text
terminal 2 {
  output content { lang en content "Confirmed." }
  output url { lang en url "https://example.org/confirmation" label "Open" }
}
```

Las salidas son datos de presentación; el motor no navega por ellas. Consulta [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

## Análisis sintáctico, validación y exportación

Descarga [reference.flowdsl](https://docs.execkernel.org/examples/reference/flowdsl-syntax/reference.flowdsl) para obtener una definición bilingüe completa, con condiciones, una suscripción de webhook y salidas terminales. La importación no envía notificaciones.

Fragmento de importación/exportación (con la cadena DSL completa en `$source`):

```php
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

$graph = (new SchemaImporter(strict: true))->importDsl($source);
$canonical = (new FlowDslExporter())->export($graph);
```

La cadena exportada conserva los datos de grafo representados y el orden significativo de las listas. Escribe las condiciones en forma completa, emite un `default_lang` explícito y no conserva comentarios, espacios originales, la escritura abreviada ni etiquetas exclusivas de importación. Volver a importar la exportación del ejemplo completo produce la misma definición de grafo portable.

| Fallo | Diagnóstico |
|---|---|
| Token o escape de cadena no válido, puntuación ausente o entrada posterior al documento | `ImporterParseException`, `EK-LOADER-004`, con `format: "flowdsl"`, `reason`, `line` y `column` |
| Declaración, ID de nodo/arista, idioma de metadatos o idioma de etiqueta duplicados | Motivo del analizador como `duplicate_declaration`, `duplicate_node` o `duplicate_edge` |
| Campo no admitido | `unsupported_graph_field`, `unknown_flow_field`, `unknown_field` o el motivo específico de nodo/arista |
| Sintaxis abreviada no admitida | `rule_block_required` o `invalid_context_operator` |
| Ninguna raíz o varias raíces | `MissingRootException` o `MultipleRootsException` |
| Sintaxis temporal dentro de `when time` | Un diagnóstico TimeDSL; consulta la [tabla de errores temporales](https://docs.execkernel.org/es/reference/timedsl-syntax/) |
| Sintaxis válida con referencias o parámetros de grafo no válidos | Validación del grafo, después del análisis; consulta [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/guides/graph-tools/) |

En el ejemplo descargable, cambiar `ready == true` por `ready = true` produce `invalid_context_operator`, línea 31, columna 32. `expected` es null o el token/campo esperado. Las coordenadas dependen de la entrada.
## Alias y formas anteriores admitidos

El campo de salida opcional `value` acepta una cadena y se convierte en `url` para `url`/`redirect` o en `content` para `content`. Es ambiguo para `mixed` y tipos personalizados, por lo que se rechaza en ellos. No proporciones a la vez `value` y su campo de destino. Utiliza preferentemente el campo canónico con su nombre.
