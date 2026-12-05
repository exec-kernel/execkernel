---
title: "Importación y exportación de grafos · Mermaid"
description: "Elige un formato de intercambio, representa un grafo con Mermaid y recupera su definición desde un documento enriquecido."
---

Exportar un grafo permite entregar su definición a otra parte de tu aplicación o facilitar que alguien revise su estructura. Cada uso necesita información distinta. Una definición reutilizable debe conservar las condiciones, los idiomas y las salidas terminales; un diagrama legible puede mostrar una selección mucho menor.

ExecKernel ofrece representaciones JSON, YAML y FlowDSL de la definición cargada. Mermaid añade una proyección visual y un modo **enriquecido**, o `rich`, que incorpora la definición junto al dibujo. Elige la representación según lo que necesite hacer quien la reciba.

## Elegir un camino admitido

Importar consiste en construir un `Graph` a partir de una representación. Exportar serializa un `Graph` existente; no conserva el formato ni los comentarios del archivo de origen.

| Representación | Camino de entrada desde PHP | Camino de exportación |
| --- | --- | --- |
| JSON | Decodificar a un array y llamar a `SchemaImporter::importJson()`. | `GraphSchemaExporter::export($graph, 'json')`; CLI con `--format=json`. |
| YAML | Analizar con `Yaml` de Symfony y pasar el array resultante a `SchemaImporter::importJson()`. | `GraphSchemaExporter::export($graph, 'yaml')`; CLI con `--format=yaml`. |
| FlowDSL | `SchemaImporter::importDsl()` recibe el texto DSL. | `FlowDslExporter::export($graph)` desde PHP. |
| Mermaid enriquecido | `MermaidImporter::import()` devuelve un array; `ArrayGraphLoader` construye el grafo a partir de él. | `MermaidExporter` con `mode: 'rich'`; CLI con `--format=mermaid-rich`. |
| Mermaid visual | Sirve para mostrar el grafo, sin información suficiente para recuperar su definición. | `MermaidExporter` en su modo visual predeterminado; CLI con `--format=mermaid`. |

El comando `graph export` lee archivos JSON, YAML y FlowDSL. Los archivos FlowDSL deben utilizar la extensión `.dsl` o `.flowdsl`. El comando no ofrece FlowDSL como formato de salida, y los documentos Mermaid entran mediante el importador PHP, no como entrada directa de la CLI.

Los detalles de carga se desarrollan en [Definiciones de grafos en JSON y YAML](https://docs.execkernel.org/es/graphs/json-yaml/) y [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/). `MermaidImporter` también admite el subconjunto de Mermaid anotado de ExecKernel, que aporta información del grafo como los idiomas y la raíz. Es un formato de entrada definido; un dibujo Mermaid cualquiera no se convierte automáticamente en un grafo ejecutable. El camino enriquecido que se explica a continuación permite recuperar un grafo exportado por ExecKernel.

## Exportar una definición en JSON o YAML

Retomamos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Su raíz, el nodo `10`, ofrece una guía mediante la arista `101` y una práctica mediante la arista `102`. La arista de práctica exige `practiceEnabled: true`. La definición incluye registros de presentación en inglés y español, además de salidas para los dos terminales.

Con [learning-path.json](../../examples/graphs/learning-path.json) en la carpeta de tu proyecto, estos comandos escriben dos representaciones del grafo cargado:

```bash
vendor/bin/execkernel graph export learning-path.json --format=json --out=learning-path.exported.json
vendor/bin/execkernel graph export learning-path.json --format=yaml --out=learning-path.exported.yaml
```

`--format` selecciona el serializador y `--out` indica el archivo de destino. Ambos resultados conservan los datos admitidos del grafo, incluida la condición de la arista `102` y los dos idiomas. El exportador escribe su esquema plano, por lo que los nombres de campos, los valores predeterminados y la disposición pueden diferir del archivo original aunque la definición cargada sea equivalente.

Tu aplicación puede analizar cualquiera de los dos archivos e importar el array resultante. Convertirlo a YAML no convierte YAML en un loader nativo de archivos: el parser de YAML sigue siendo quien entrega los datos que recibe el importador.

## Representar una vista con Mermaid

Para revisar los recorridos disponibles, exporta una proyección visual:

```bash
vendor/bin/execkernel graph export learning-path.json --format=mermaid --lang=es --orientation=TD --out=learning-path.es.mmd
```

`--lang=es` selecciona los títulos y las etiquetas que aparecen en el dibujo. `--orientation=TD` dispone el grafo de arriba abajo; `LR` permite organizarlo de izquierda a derecha. Esta es la fuente exportada:

```mermaid
flowchart TD
  n10(["ROOT · 10 · ¿Cómo quieres aprender?"])
  n20(("TERMINAL · 20 · Guía seleccionada"))
  n30(("TERMINAL · 30 · Práctica seleccionada"))
  n10 -->|"E101 · Leer la guía"| n20
  n10 -->|"E102 · Practicar en el navegador ［1 rule］"| n30
```

![Representación Mermaid de la raíz 10 con dos ramas: la arista 101 lleva al terminal de guía 20 y la arista 102 lleva al terminal de práctica 30 e indica que tiene una condición.](../../assets/graphs/cards-03/learning-path-mermaid-es.svg)

La figura representa la [fuente Mermaid exportada](../../examples/graphs/learning-path.es.mmd). El exportador identifica la raíz con `ROOT` y los terminales con `TERMINAL`, conserva sus identificadores numéricos a la vista e incluye los de las aristas en sus etiquetas. La anotación `［1 rule］` indica a quien revisa el grafo que la práctica tiene una condición.

El dibujo no muestra qué comprueba esa condición. También deja fuera el otro idioma, las descripciones, los datos de aplicación en `extras`, las salidas terminales y la configuración de webhooks. Los títulos y las etiquetas se simplifican para representarlos de forma segura. Esta vista permite comprender los recorridos, pero tu aplicación no puede reconstruir la definición original a partir del dibujo por sí solo.

## Conservar la definición junto al diagrama

Utiliza el modo enriquecido cuando quien reciba el archivo necesite tanto una vista legible como un grafo recuperable:

```bash
vendor/bin/execkernel graph export learning-path.json --format=mermaid-rich --lang=es --orientation=TD --out=learning-path.es.rich.mmd
```

El dibujo visible es el mismo. El archivo también contiene comentarios identificados con `%% execkernel-rich:`, `%% execkernel-view:` y `%% execkernel-dsl:`. En ellos se guardan la versión del documento, la vista seleccionada y una definición FlowDSL codificada. El renderizador de Mermaid ignora esos comentarios; ExecKernel los utiliza para recuperar el grafo.

| Datos de este ejemplo | Archivo visual | Archivo enriquecido |
| --- | --- | --- |
| Nodos, recorridos e identificadores | Aparecen en el dibujo. | Aparecen y se conservan en la definición incluida. |
| Condición de la arista `102` | Indica que hay una regla. | Conserva el predicado `practiceEnabled == true`. |
| Presentación en inglés y español | Muestra el idioma seleccionado. | Conserva los seis registros de metadatos y las cuatro etiquetas. |
| Salidas terminales | No aparecen en el dibujo. | Conserva los cinco registros de salida. |

Conserva el [archivo Mermaid enriquecido](../../examples/graphs/learning-path.es.rich.mmd) completo, incluidos sus comentarios. Copiar solo las líneas visibles del flowchart elimina la definición incorporada.

### Recuperar un Graph desde PHP

`MermaidImporter` lee el documento y devuelve los datos de la definición. Después, `ArrayGraphLoader` los comprueba y construye el `Graph` que puede utilizar tu aplicación. El importador necesita una versión de compatibilidad del motor; este ejemplo utiliza `1.0.0`, que también es el valor predeterminado del loader incluido.

En una aplicación PHP que ya haya cargado el autoloader de Composer:

```php
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

$diagram = file_get_contents('learning-path.es.rich.mmd');
$importer = new MermaidImporter(engineVersion: '1.0.0');
$definition = $importer->import($diagram);

$graph = (new ArrayGraphLoader(
    payload: $definition,
    engineVersion: '1.0.0',
))->load('learning-path');
```

El argumento final comprueba que el grafo importado sea el esperado, `learning-path`. El grafo recuperado contiene los identificadores originales, los dos idiomas, la condición de práctica y las salidas terminales. El código de tu aplicación que trabaja con grafos puede utilizarlo como utilizaría uno cargado desde JSON.

Para conservar la definición recuperada en un archivo JSON, entrega ese `Graph` al exportador de esquema:

```php
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;

$json = (new GraphSchemaExporter())->export($graph, 'json');
file_put_contents('learning-path.recovered.json', $json);
```

El [ejemplo PHP completo](../../examples/graphs/import-rich-mermaid.php) incluye la carga de dependencias, las comprobaciones de lectura y escritura y nombres opcionales para los archivos de entrada y salida. Si quieres realizar la conversión como un comando, ejecútalo desde la carpeta de tu proyecto:

```bash
php import-rich-mermaid.php learning-path.es.rich.mmd learning-path.recovered.json
vendor/bin/execkernel validate learning-path.recovered.json --json
```

La definición recuperada valida con tres nodos, dos aristas, dos terminales y ninguna advertencia. También puedes consultar directamente el [JSON recuperado](../../examples/graphs/learning-path.recovered.json).

La importación enriquecida comprueba además que la proyección visible coincida con la definición que contiene. Editar únicamente una etiqueta de nodo o un recorrido en el dibujo Mermaid provoca un error de correspondencia. Modifica la definición del grafo y vuelve a exportarla para mantener los datos y el dibujo de acuerdo.

## Exportar la configuración de webhooks de forma explícita

Las definiciones de webhooks pueden contener destinos, suscripciones a eventos y secretos. La exportación enriquecida exige una elección explícita cuando el grafo los contiene:

```bash
vendor/bin/execkernel graph export graph-with-webhooks.json --format=mermaid-rich --include-webhooks --out=graph-with-webhooks.rich.mmd
```

En este comando, `graph-with-webhooks.json` representa una definición propia que contiene webhooks. Sin `--include-webhooks`, la exportación enriquecida falla en lugar de eliminarlos silenciosamente. Desde PHP, el argumento correspondiente es `includeWebhooks: true` en `MermaidExporter::export()`.

La definición incluida está codificada, no cifrada. Las exportaciones JSON, YAML y FlowDSL también incluyen la configuración de webhooks almacenada; esta opción de Mermaid no es un ajuste general para ocultar datos. Comparte una exportación visual cuando solo haga falta revisar los recorridos y distribuye una definición completa únicamente donde corresponda compartir su configuración.
