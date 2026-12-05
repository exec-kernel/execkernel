---
title: "FlowDSL"
description: "Lee y escribe declaraciones de grafos con FlowDSL, impórtalas en ExecKernel y corrige un diagnóstico real de sintaxis."
---

FlowDSL es una notación de texto para definir un grafo de ExecKernel. Da a los nodos, aristas, condiciones y salidas terminales sus propias declaraciones, de modo que quien revise una definición puede leer una conexión junto con sus etiquetas y las condiciones que la regulan. Tu aplicación importa ese texto como un `Graph` y utiliza el grafo con el motor.

Elige FlowDSL cuando esa agrupación facilite a tu equipo escribir y revisar el proceso. [JSON o YAML](https://docs.execkernel.org/es/graphs/json-yaml/) pueden encajar mejor si otras herramientas ya producen la definición como datos estructurados. La elección cambia cómo se escribe la definición; tu aplicación sigue aportando el contexto de ejecución y gestionando los resultados que devuelve ExecKernel.

Retomaremos el **grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/)**. La raíz `10` ofrece la guía mediante la arista `101`, que termina en el nodo `20`, y la práctica en el navegador mediante la arista `102`, que termina en el nodo `30`. La arista de práctica exige `practiceEnabled: true`. La definición FlowDSL descargable incluye la misma presentación en inglés y español y las mismas salidas terminales de ese grafo.

![Grafo de aprendizaje con raíz 10, terminal de guía 20 y terminal de práctica 30. La arista 102 exige que practiceEnabled sea true.](../../assets/graphs/cards-03/learning-path-es.svg)

## Leer la estructura

Una definición comienza con `flow` y el código del grafo. El siguiente extracto de estructura muestra los nodos y conexiones; la presentación, la condición y las salidas terminales se añaden en las secciones siguientes.

```text
flow learning-path {
  lang en, es
  default_lang en

  nodes {
    node 10 root
    node 20 terminal
    node 30 terminal
  }

  edges {
    edge 101: 10 -> 20 {}
    edge 102: 10 -> 30 {}
  }
}
```

`flow learning-path` establece la identidad del grafo. `lang` enumera los idiomas de presentación admitidos, y `default_lang` indica el predeterminado. Estas declaraciones describen el grafo; no eligen el idioma de un recorrido concreto. Tu aplicación solicita ese idioma cuando llama al motor.

Dentro de `nodes`, cada declaración asigna a un nodo su ID entero. `root` selecciona el nodo inicial y `terminal` marca un punto donde termina la navegación. Dentro de `edges`, el ID anterior a los dos puntos identifica la elección. Los dos IDs posteriores indican el origen y el destino: `edge 102: 10 -> 30` es la opción de práctica desde la raíz hasta el terminal `30`.

## Asociar la presentación al elemento que describe

Para dar a la raíz un título e instrucciones, amplía su declaración de nodo con bloques `meta` por idioma:

```text
node 10 root {
  meta en {
    title "How would you like to learn?"
    description "Choose a guide to read or an exercise to try."
    extras {"screen": "learning-choice"}
  }
  meta es {
    title "¿Cómo quieres aprender?"
    description "Elige una guía para leer o un ejercicio para practicar."
    extras {"screen": "learning-choice"}
  }
}
```

El bloque `meta en` describe este nodo en inglés; `meta es` aporta la presentación en español del mismo nodo. El texto entre comillas se convierte en el título o la descripción que el motor puede incluir en su payload. El mapa `extras` contiene datos de la aplicación, aquí el nombre de una pantalla que tu aplicación podría mostrar.

El archivo completo también asigna a ambos terminales sus títulos traducidos. Mantener esos registros dentro de cada nodo hace visible su asociación al editar, aunque el grafo importado almacene los metadatos separados de la estructura del nodo.

Las aristas utilizan `label` para el texto visible de cada elección. La condición aparece en la misma declaración:

```text
edges {
  edge 101: 10 -> 20 {
    label en "Read the guide"
    label es "Leer la guía"
  }
  edge 102: 10 -> 30 {
    label en "Practise in the browser"
    label es "Practicar en el navegador"
    when context_value practiceEnabled == true
  }
}
```

La cláusula `when` asocia la regla incorporada `context_value` a la arista `102`. Indica la entrada del contexto, la comparación y el valor esperado. Es una declaración de regla: pide al motor que lea `practiceEnabled` del contexto aportado por tu aplicación. No asigna ese valor.

Aquí, `true` es un booleano. La regla compara tanto el valor como el tipo, de modo que un contexto de aplicación con `practiceEnabled: true` la satisface, mientras que `false` o la cadena `"true"` no lo hacen. Cuando falla la regla, el motor puede devolver la opción de práctica como bloqueada; la guía sigue disponible.

## Describir los resultados terminales

El bloque `terminals` asocia salidas con IDs de nodos terminales. Este extracto contiene las salidas en español de la guía y el destino común de práctica; el archivo completo también incluye las salidas en inglés de la guía.

```text
terminals {
  terminal 20 {
    output content {
      lang es
      content "Lee la guía a tu ritmo."
    }
    output url {
      lang es
      url "https://example.org/learning/guide"
      label "Abrir la guía"
    }
  }
  terminal 30 {
    output redirect {
      url "https://example.org/learning/practice"
    }
  }
}
```

`output content` aporta texto; `output url`, un enlace y su etiqueta; `output redirect`, un destino de navegación. El campo `lang` asocia una salida traducida con un idioma. La redirección de práctica no tiene `lang`, por lo que puede devolverse el mismo destino para ambos idiomas.

Estas declaraciones se convierten en datos del payload terminal. Tu aplicación realiza la presentación o navegación correspondiente cuando los recibe. FlowDSL describe ese resultado sin incluir las operaciones de negocio de la aplicación dentro de la definición. Las URLs anteriores son destinos de ejemplo; [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica cómo utiliza una aplicación estos tipos de salida.

## Importar el texto completo

En un proyecto PHP que ya haya cargado el autoloader de Composer, lee el archivo completo y pasa su contenido a `SchemaImporter::importDsl()`:

```php
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$source = file_get_contents(__DIR__ . '/learning-path.flowdsl');
if ($source === false) {
    throw new RuntimeException('Could not read the FlowDSL file.');
}

$importer = new SchemaImporter(strict: true);
$graph = $importer->importDsl($source);
```

El importador analiza las declaraciones, comprueba la definición resultante y devuelve un `Graph`. `strict: true` incluye comprobaciones de presentación en el idioma predeterminado y de tipos de condición conocidos y sus parámetros. El archivo completo supera esas comprobaciones y produce un grafo con tres nodos, dos aristas y raíz `10`.

Tu aplicación ya puede pasar `$graph` al motor, igual que haría con un grafo construido en PHP o cargado desde JSON. El texto del lenguaje deja de ser necesario para seleccionar una elección.

Si prefieres una interfaz de carga que acepte directamente un archivo o texto en lugar de leer el archivo por tu cuenta, `DslGraphLoader` la proporciona. [Loaders y repositorios de grafos](https://docs.execkernel.org/es/graphs/loaders-repositories/) explica cómo encajan los loaders en el código de la aplicación.

## Exportar un grafo de nuevo a FlowDSL

`FlowDslExporter` recibe un `Graph` cargado y escribe la forma canónica de las declaraciones:

```php
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;

$canonicalSource = (new FlowDslExporter())->export($graph);
```

`$canonicalSource` es una cadena que se puede importar con `importDsl()`. El exportador reconstruye las declaraciones a partir de los objetos del grafo. Por ello, conserva los datos del grafo, en lugar de los comentarios, espacios o formas abreviadas del archivo original.

Por ejemplo, la condición breve de práctica se exporta como:

```text
when condition context_value {
  params {"key":"practiceEnabled","operator":"==","value":true}
}
```

Esta forma completa contiene la misma regla y los mismos parámetros que `when context_value practiceEnabled == true`. Importar el texto exportado completo recupera la misma definición, incluida su presentación por idioma y sus salidas.

## Corregir un diagnóstico de sintaxis

Supongamos que cambias la condición de práctica del archivo descargable para utilizar un único signo igual:

```text
when context_value practiceEnabled = true
```

Un único `=` no es un operador de comparación admitido por esta cláusula. La importación del archivo modificado lanza `ImporterParseException`. Sus propiedades `ekCode` y `context` identifican el fallo:

```json
{
  "ek_code": "EK-LOADER-004",
  "format": "flowdsl",
  "graph_code": "learning-path",
  "reason": "invalid_context_operator",
  "line": 48,
  "column": 42,
  "expected": null
}
```

La línea y la columna se refieren al archivo completo modificado. `reason` indica que el parser estaba leyendo el operador de comparación; la posición señala el único signo igual. Corrige la declaración:

```text
when context_value practiceEnabled == true
```

El archivo corregido se importa correctamente. Otro problema, como cambiar el destino de la arista de `30` al nodo no declarado `99`, puede tener sintaxis FlowDSL válida y fallar después en la validación del grafo. En ese caso, el diagnóstico identifica la arista y su destino inválido en lugar de una posición de sintaxis. [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) desarrolla esas correcciones estructurales.

## Definición completa y validación

Descarga [learning-path.flowdsl](https://docs.execkernel.org/examples/graphs/learning-path.flowdsl) para obtener la definición bilingüe completa, o [load-learning-path-dsl.php](https://docs.execkernel.org/examples/graphs/load-learning-path-dsl.php) para consultar el ejemplo PHP completo de importación y exportación canónica. El ejemplo PHP espera que la definición esté a su lado y que el directorio `vendor/` de Composer esté en ese mismo directorio del proyecto.

La CLI reconoce los archivos FlowDSL con extensión `.flowdsl` o `.dsl`. Para validar la definición descargada:

```bash
vendor/bin/execkernel validate learning-path.flowdsl --json
```

El informe contiene `ok: true`, tres nodos, dos aristas, dos nodos terminales y ninguna advertencia. Para consultar todas las declaraciones y formas admitidas, acude a la [referencia de sintaxis FlowDSL](https://docs.execkernel.org/es/reference/flowdsl-syntax/).
