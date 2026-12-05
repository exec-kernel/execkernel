---
title: "Referencia de sintaxis de FlowDSL"
description: "Consulta los tokens de FlowDSL, las declaraciones, las formas de condición, los campos de output y los diagnósticos del parser."
---

FlowDSL declara un grafo mediante texto. `FlowDslParser::parse(string $source): array` produce la representación plana del grafo; `SchemaImporter::importDsl(string $code): Graph` también lo construye y valida. Una declaración sintácticamente válida puede fallar después por una referencia, un dato de presentación o una regla.

Esta referencia utiliza `NAME`, `INT`, `STRING` y `VALUE` como categorías de tokens, no como palabras que debas escribir. Los ejemplos indicados como fragmentos pertenecen a la declaración envolvente que se señala. Para una introducción progresiva, consulta [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/); para las restricciones de las entidades, el [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/).

## Tokens, valores y separadores

| Categoría | Forma admitida |
|---|---|
| Palabra clave | Palabras que distinguen mayúsculas y minúsculas, como `flow`, `nodes`, `meta` y `when`. El cuerpo de TimeDSL tiene sus propias reglas. |
| `NAME` | Un átomo sin comillas o una cadena con comillas dobles. Utiliza comillas si el código del grafo, nombre de regla, clave de mapa o idioma contiene espacios o delimitadores. |
| `STRING` | Cadena JSON con comillas dobles y escapes JSON, como `\n`, `\"` o escapes Unicode. Las comillas simples no delimitan cadenas. |
| `INT` | Entero decimal con signo opcional, sin signo positivo ni ceros iniciales redundantes; dentro del rango de enteros de PHP. Los IDs no pueden llevar comillas ni fracciones. |
| `VALUE` numérico | Entero o número de coma flotante finito con sintaxis JSON, incluida la notación exponencial. Se rechazan enteros fuera de rango y números no finitos. |
| Otros `VALUE` escalares | Cadena entre comillas, `true`, `false` o `null`. Los nombres sin comillas no sirven como valores de cadena generales. |
| `VALUE` array | `[VALUE, VALUE]`; se admite `[]`. Sin coma final. |
| `VALUE` mapa | `{NAME: VALUE, NAME: VALUE}`; se admite `{}`. Las claves pueden ir entre comillas; se rechazan las duplicadas. |
| Comentarios | `//` hasta el final de línea y bloques `/* ... */`. |
| Espacio en blanco | Los espacios y saltos de línea separan tokens; la indentación no crea estructura. |

El lexer reconoce `->`, `==`, `!=`, `>=`, `<=`, llaves, corchetes, coma, dos puntos, punto y coma, `=`, `<` y `>`. Reconocer un token no lo hace válido en cualquier producción: un único `=` no es un operador de comparación de contexto.

Puede añadirse un punto y coma después de una declaración de nivel `flow`, un campo dentro del cuerpo de nodo o arista, o un campo de un objeto `meta`, etiqueta, condición u output. No es un terminador universal: no lo añadas después de las declaraciones individuales `node`, `edge`, `terminal` u `output` dentro de sus bloques de colección. Los valores anidados utilizan comas. El parser rechaza una profundidad recursiva de valores mayor que 64.

## Documento y declaraciones del grafo

Un documento contiene exactamente un `flow NAME { ... }`, sin contenido posterior. Cada declaración de nivel `flow` puede aparecer una vez. Su orden es flexible.

| Declaración dentro de `flow` | Campo plano o efecto | Valor por defecto o restricción |
|---|---|---|
| `graph_id INT` | `graph_id` | Se omite para obtener null. |
| `lang NAME, NAME` | `allowed_langs` | Se omite para obtener `[]`. Si se declara, requiere al menos un nombre. |
| `default_lang NAME` | `default_lang` | Si se omite, primer idioma declarado o null. |
| `default_lang null` | Idioma por defecto explícitamente null | Lo mantiene sin definir aunque exista `lang`. |
| `version NAME` | `graph_version` | Opcional. Se aplica la compatibilidad de versión del grafo. |
| `dsl_version NAME`, `schema_version NAME` | Versión del modelo correspondiente | Opcionales. |
| `tags [VALUE, ...]` | Anotaciones de importación | Cada valor debe ser exactamente `"stable"`, `"draft"` o `"deprecated"`. |
| `nodes { ... }` | Declaraciones de nodo | Obligatorio, con exactamente un flag `root`. |
| `edges { ... }` | Declaraciones de arista | Obligatorio, incluso al comprobar un fragmento que aún no forma un grafo válido. |
| `terminals { ... }` | Marcado de terminales y outputs | Opcional. |
| `webhooks VALUE` | Suscripciones del grafo | Sintácticamente requiere un array/mapa; la validación de suscripciones comprueba después su forma. |

`description` y `default_context` no están admitidos en el nivel `flow`. Otros campos desconocidos también generan error. Tu aplicación suministra el contexto al utilizar el motor.

Los tags se comprueban al importar y pueden producir advertencias de deprecación. No se almacenan como campo de `Graph` ni se reconstruyen al exportar.

## Nodos y metadatos

La producción de nodo es `node INT [root] [terminal] [{ ... }]`. Aquí los corchetes indican sintaxis opcional; no se escriben. Cada flag puede aparecer una vez y su orden puede invertirse. La validación del grafo rechaza una raíz terminal.

El cuerpo admite declaraciones `meta NAME { ... }` para distintos idiomas y, como máximo, una declaración `webhooks VALUE`. Los IDs de nodo deben ser únicos.

| Campo de `meta LANGUAGE { ... }` | Sintaxis | Contrato |
|---|---|---|
| `id` | `INT` | ID opcional de persistencia del metadato. |
| `title` | `STRING` | Obligatorio. La validación del grafo exige texto con contenido. |
| `subtitle`, `description` | `STRING` o `null` | Opcionales; null por defecto. |
| `extras` | `VALUE` array/mapa o `null` | Opcional; null por defecto. |

Cada campo puede aparecer una vez en un bloque de metadatos. Por ejemplo, este fragmento de nodo declara un título en inglés y datos de pantalla de la aplicación:

```text
node 1 root {
  meta en {
    title "Select a result"
    extras {"screen": "selection", "ratios": [1.0, 2]}
  }
}
```

El parser añade `node_id: 1` y `lang: "en"` al registro de metadatos. El decimal `1.0` conserva su tipo float y `2` sigue siendo entero.

## Aristas y etiquetas

Una arista siempre tiene cuerpo, aunque esté vacío:

```text
edge 10: 1 -> 2 {}
```

El primer entero es el ID de la arista; los siguientes identifican los nodos de origen y destino. Los IDs de arista deben ser únicos. La validación del grafo comprueba que existan los extremos y rechaza bucles directos y conexiones repetidas.

El cuerpo de arista admite `label`, `when` y, como máximo, una declaración `webhooks`. Las etiquetas utilizan:

```text
label en "Confirm" {
  description "Confirm the current selection."
  extras {"icon": "check"}
}
```

El cuerpo que sigue al texto es opcional. Sus únicos campos son `description` (cadena/null) y `extras` (array/mapa/null). Cada arista puede tener una etiqueta por idioma. El parser aporta su `edge_id`.

## Condiciones: forma completa y abreviaturas disponibles

Cada `when` añade condiciones a la arista que lo contiene. Se combinan con AND en el orden declarado; no existe una producción general `or`.

| Forma dentro de una arista | Condición producida |
|---|---|
| `when condition NAME { params VALUE version STRING }` | `rule: NAME`, con el array/mapa de parámetros y la versión opcional. `params` toma `[]` por defecto; `version` puede omitirse o ser null. |
| `when context_value NAME OP VALUE` | `context_value` con `key`, `operator` y `value`. |
| `when context_value NAME exists` | `context_value` con `operator: "exists"` y `value: null`. |
| `when context_value NAME not_exists` | La misma forma, con `operator: "not_exists"`. |
| `when visited_node INT` | `visited_node` con `nodeId: INT`; se aplica el valor por defecto que exige la visita. |
| `when rule STRING` | `custom_rule` con `handler: STRING`. Siguen aplicándose los requisitos de registro y ejecución. |
| `when time { ... }` | Una o varias condiciones temporales canónicas compiladas desde [TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/). |

La abreviatura de contexto acepta exactamente `==`, `!=`, `>`, `<`, `>=`, `<=`, `in`, `not_in`, `exists` y `not_exists`. El operador se escribe sin comillas. Los de existencia no reciben operando; los demás requieren un `VALUE` con su tipo.

Por ejemplo, este fragmento exige uno de dos niveles de servicio:

```text
when context_value tier in ["standard", "priority"]
```

Produce `{"rule":"context_value","params":{"key":"tier","operator":"in","value":["standard","priority"]}}`. La comparación de pertenencia del runtime distingue los tipos.

Utiliza la forma completa para `contains`, `not_contains`, `selected_edge`, flags negativos de historial y otras combinaciones de parámetros. No existen las abreviaturas `when selected_edge 11` ni `when context_value name contains "x"`. Este fragmento válido expresa la segunda:

```text
when condition context_value {
  params {"key": "name", "operator": "contains", "value": "x"}
  version "1.0.0"
}
```

La forma completa conserva el nombre de regla; no aplica los aliases de `RuleFactory` del esquema anidado. Utiliza los nombres del evaluador recogidos en [Reglas integradas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/). Una extensión registrada puede utilizar su propio nombre mediante la forma completa, según la configuración de registro y validación del loader.

## Terminales y outputs

Dentro de `terminals`, escribe `terminal INT { output NAME { ... } ... }`. El nodo también debe estar declarado en `nodes`. El bloque lo marca como terminal aunque su declaración de nodo omita el flag. Cada nodo puede tener un único bloque terminal, con cero o varios outputs.

| Campo de `output TYPE { ... }` | Sintaxis y significado |
|---|---|
| `lang` | `NAME` de idioma opcional. Omítelo para un output independiente del idioma; aquí `null` sin comillas es un nombre, no un literal null. |
| `url`, `content`, `label`, `open_behavior` | `STRING` o `null` opcionales, sujetos a la validación del tipo de output. |
| `value` | Alias `STRING` opcional: se convierte en `url` para `url`/`redirect`, o en `content` para `content`. |

`value` resulta ambiguo para `mixed` y tipos personalizados, por lo que se rechaza. No declares a la vez `value` y su campo de destino. Los campos no pueden repetirse y se rechazan los desconocidos aunque el tipo de output esté registrado.

Este fragmento de terminal separa un contenido y un enlace:

```text
terminal 2 {
  output content { lang en value "Confirmed." }
  output url { lang en url "https://example.org/confirmation" label "Open" }
}
```

Las declaraciones producen datos que tu aplicación puede mostrar. No abren la URL. La [referencia de payloads](https://docs.execkernel.org/es/reference/node-terminal-payloads/) describe los campos emitidos y la selección por idioma.

## Análisis, validación y exportación

El archivo completo [reference.flowdsl](../../examples/reference/flowdsl-syntax/reference.flowdsl) incluye configuración del grafo, metadatos y etiquetas bilingües, tres formas de condición, una condición temporal, una suscripción webhook y outputs terminales. Su raíz `1` ofrece confirmar en el terminal `2` o consultar información en el terminal `3`. Importar la suscripción configura datos; no realiza una entrega.

En un proyecto Composer existente, estas son las operaciones relevantes. `$source` es la cadena FlowDSL completa y `$graph`, el grafo devuelto:

```php
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

$graph = (new SchemaImporter(strict: true))->importDsl($source);
$canonical = (new FlowDslExporter())->export($graph);
```

La cadena exportada conserva los datos representados en el grafo y el orden significativo de las listas. Escribe las condiciones en forma completa, declara `default_lang` explícitamente y no conserva comentarios, espaciado original, abreviaturas ni tags que sólo sirven durante la importación. Reimportar la exportación del archivo completo produce la misma definición portable del grafo.

| Fallo | Diagnóstico |
|---|---|
| Token o escape inválido, puntuación ausente o contenido posterior | `ImporterParseException`, `EK-LOADER-004`, con `format: "flowdsl"`, `reason`, `line` y `column` |
| Declaración, ID de nodo/arista o idioma de metadato/etiqueta duplicado | Motivo del parser como `duplicate_declaration`, `duplicate_node` o `duplicate_edge` |
| Campo no admitido | `unsupported_graph_field`, `unknown_flow_field`, `unknown_field` o el motivo específico del nodo/arista |
| Abreviatura no admitida | `rule_block_required` o `invalid_context_operator` |
| Ninguna raíz o varias raíces | `MissingRootException` o `MultipleRootsException` |
| Sintaxis temporal dentro de `when time` | Diagnóstico de TimeDSL; véase la [tabla de errores temporales](https://docs.execkernel.org/es/reference/timedsl-syntax/) |
| Sintaxis válida con referencias o parámetros inválidos | Validación del grafo posterior al análisis; véase [Validación de grafos y diagnósticos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) |

Cambiar `ready == true` por `ready = true` en el archivo descargable produce `invalid_context_operator`, línea `31`, columna `32`. La posición corresponde a ese archivo exacto; las ediciones la cambian. `expected` puede ser null o indicar el token/campo esperado por el parser. Conserva estas coordenadas con el diagnóstico, sin interpretar todo `EK-LOADER-004` como JSON mal formado.
