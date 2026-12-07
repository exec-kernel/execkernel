---
title: "Definir grafos"
description: "Las partes de una definición de grafo, sus idiomas y sus salidas terminales."
---

Una definición de grafo describe un proceso una sola vez, y todas las sesiones la comparten. En [Tu primer grafo](../getting-started/first-graph.md) vimos una definición completa; aquí examinaremos cada parte con más detalle para que puedas escribir la tuya.

## Estructura

En el ejemplo de entrega, el nodo `1` es la raíz y las aristas `10` y `20` conducen a los terminales `2` y `3`. Todo está conectado mediante identificadores enteros. `root_node_id` indica dónde empiezan las sesiones, `nodes` enumera los pasos y marca los finales con `is_terminal`, y `edges` los conecta. `conditions` y `labels` hacen referencia a aristas, mientras que `metadata` y `outputs` hacen referencia a nodos.

Como los textos y las reglas están separados de la estructura, puedes cambiar el texto de un botón sin tocar el recorrido. Mantén los identificadores como números: `"1"` y `1` no son lo mismo. Un código de grafo identifica la definición; la API HTTP admite también un identificador de grafo numérico opcional. La raíz es fija en la definición, mientras que el nodo actual de una sesión va cambiando.

## Títulos, etiquetas e idiomas

Los **metadatos** de un nodo pueden contener `title`, `subtitle`, `description` y `extras`, que admite datos libres para tu aplicación, como el nombre de una vista que quieras mostrar. La **etiqueta** de una arista contiene su `text`.

Para cada uno de estos registros, el motor selecciona el idioma solicitado, después el `default_lang` del grafo y, por último, cualquiera disponible. Esto ocurre registro por registro, por lo que un grafo traducido a medias produce una pantalla traducida a medias. Solicitar un idioma que no está en `allowed_langs` se rechaza. Para añadir español a nuestro grafo de entrega, incluye `es` en esa lista y añade las etiquetas, los metadatos y las salidas localizados. La [versión bilingüe completa](https://docs.execkernel.org/examples/guides/delivery-options-bilingual.json) mantiene los mismos identificadores y la misma regla. Es una definición alternativa al archivo del inicio rápido en inglés, no un segundo archivo con el mismo código dentro de un catálogo.

## Salidas terminales

Las salidas son lo que recibe tu aplicación cuando una sesión termina. Un terminal puede tener varias o ninguna.

| Tipo | Campos obligatorios | Uso habitual |
| --- | --- | --- |
| `content` | `content` | Mostrar un mensaje |
| `url` | `url` | Ofrecer un enlace |
| `redirect` | `url` | Enviar al usuario a otro lugar |
| `mixed` | `content`, `url` | Un mensaje con su enlace |

`label` y `open_behavior` son opcionales. ExecKernel solo devuelve los datos; mostrarlos o redirigir al usuario es responsabilidad de tu código.

Los idiomas funcionan de forma ligeramente distinta aquí: las salidas se seleccionan como **grupo**. Si traduces el mensaje de un terminal al español pero olvidas su enlace, los usuarios en español reciben solo el mensaje. Las salidas sin `lang` se incluyen con el grupo del idioma seleccionado. Mantén completas las listas de salidas de cada idioma y conserva el orden previsto. Un terminal sin salidas también es válido.

## JSON o YAML

Ambos describen el mismo grafo. JSON resulta adecuado para archivos generados; YAML es cómodo de editar a mano y permite comentarios. Utiliza la misma definición de entrega exportada como [delivery-options.yaml](https://docs.execkernel.org/examples/guides/delivery-options.yaml) y guárdala en `graphs/`. JSON tiene un cargador nativo; YAML se puede analizar con la dependencia Symfony YAML e importar como un array. Guarda el [script](https://docs.execkernel.org/examples/guides/load-yaml.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Importer\SchemaImporter;
use Symfony\Component\Yaml\Yaml;

$definition = Yaml::parseFile(__DIR__ . '/graphs/delivery-options.yaml');
$graph = (new SchemaImporter(strict: true))->importJson($definition);

echo $graph->graphCode, PHP_EOL;
```

A pesar de su nombre, `importJson()` recibe un array PHP ya decodificado. El ejemplo utiliza la representación plana de registros; no la combines con colecciones anidadas de nodos y aristas en la misma definición. Presta atención a los tipos de YAML: `value: "true"` es válido, pero es una cadena y no coincidirá con un booleano.

Ejecuta `php load-yaml.php`; imprime `delivery-options`. Puedes generar la versión YAML siguiendo [Validación y herramientas](graph-tools.md). Para consultar los campos exactos y la representación anidada alternativa, consulta el [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/).
