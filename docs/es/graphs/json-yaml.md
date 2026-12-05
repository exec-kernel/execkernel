---
title: "Definiciones de grafos en JSON y YAML"
description: "Elige JSON o YAML para una definición y carga ambas representaciones como el mismo Graph."
---

Una definición de grafo puede mantenerse en un archivo de datos que tu aplicación carga cuando necesita el grafo. Esto permite revisar los cambios de nodos, elecciones y presentación por separado del código PHP que los ejecuta. JSON y YAML pueden describir la misma definición; elegir entre ellos afecta principalmente a cómo se edita el archivo y cómo lo intercambian otras herramientas.

Esta guía retoma el **grafo de elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/)**. Una decisión en el nodo `10` lleva a la guía mediante la arista `101` o a la práctica mediante la arista `102`. La práctica exige `practiceEnabled: true` en el contexto de la sesión. Los dos archivos completos enlazados al final contienen los mismos nodos, condiciones, presentación en inglés y español y salidas terminales.

## Elegir según quién mantiene la definición y con qué herramientas

JSON encaja bien cuando otros programas generan o intercambian la definición. Su sintaxis distingue de forma explícita cadenas, números, booleanos, objetos y listas, y la misma representación se integra con naturalidad en herramientas que trabajan con JSON.

YAML puede resultar más cómodo para editar definiciones a mano. Admite comentarios y utiliza la indentación para expresar datos anidados, de modo que una condición se puede leer con menos llaves y comillas. Esa comodidad también hace que los espacios y los tipos de los valores formen parte de la edición: la indentación cambia a qué estructura pertenece un dato, y las comillas pueden cambiar su tipo.

| Si la definición se utiliza principalmente para… | Una elección práctica | Qué conviene tener presente |
| --- | --- | --- |
| Generación o intercambio entre programas | JSON | Generar JSON válido; los comentarios y las comas finales no forman parte de su sintaxis. |
| Edición manual con comentarios junto a las decisiones | YAML | Mantener una indentación coherente y distinguir el texto de los booleanos y números. |
| Intercambio entre herramientas que prefieren formatos distintos | Cualquiera, con una conversión explícita | Comprobar que la conversión conserva valores, tipos y orden de las listas. |

La elección no añade capacidades diferentes al grafo. Una vez importadas, ambas representaciones se convierten en un `Graph`; el motor recibe nodos, aristas y datos asociados, en lugar de sintaxis JSON o YAML.

## Representar la misma condición

En el grafo de aprendizaje, el siguiente registro JSON asocia una condición a la arista `102`. Es un extracto de la definición completa:

```json
{
  "conditions": [
    {
      "edge_id": 102,
      "rule": "context_value",
      "params": {
        "key": "practiceEnabled",
        "operator": "==",
        "value": true
      }
    }
  ]
}
```

El mismo extracto en YAML es:

```yaml
conditions:
  - edge_id: 102
    rule: context_value
    params:
      key: practiceEnabled
      operator: '=='
      value: true
```

El guion de YAML crea un elemento de lista. La indentación sitúa `key`, `operator` y `value` dentro de `params`. Después del análisis, son las mismas claves y valores del registro JSON: el entero `102`, la cadena `'=='` y el booleano `true`.

La regla lee `practiceEnabled` del contexto del recorrido. Ninguno de los archivos asigna ese valor a la sesión. Tu aplicación sigue aportando el contexto, y el motor lo compara con la condición declarada en el archivo.

## Cargar JSON directamente

En un proyecto PHP que ya haya cargado el autoloader de Composer, `JsonGraphLoader` acepta tanto la ruta de un archivo JSON como una cadena que contenga JSON:

```php
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$jsonGraph = (new JsonGraphLoader())->load(
    __DIR__ . '/learning-path.json',
);
```

Para este archivo, `load()` lee el JSON, decodifica sus datos, valida el grafo y devuelve un `Graph`. La aplicación puede pasar `$jsonGraph` al método `start()` del motor. No necesita convertir por su cuenta cada nodo o etiqueta del JSON en un objeto.

El nombre del archivo localiza el origen; el campo `graph_code` de la definición identifica el grafo. Cambiar el nombre de `learning-path.json` no cambia la identidad almacenada, `learning-path`.

## Analizar YAML e importar el array resultante

Para YAML, utiliza el componente Symfony YAML incluido entre las dependencias Composer de ExecKernel. Su parser convierte el documento YAML en datos PHP. Después, `SchemaImporter` interpreta esos datos como una definición de grafo de ExecKernel.

```php
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use Symfony\Component\Yaml\Yaml;

$definition = Yaml::parseFile(__DIR__ . '/learning-path.yaml');

if (!is_array($definition)) {
    throw new UnexpectedValueException(
        'The YAML document must contain a graph mapping.',
    );
}

$importer = new SchemaImporter(strict: true);
$yamlGraph = $importer->importJson($definition);
```

`parseFile()` resuelve la sintaxis YAML y los tipos de los valores. La comprobación de array descarta documentos que se decodifican como un único valor escalar; después, el importador comprueba que el array tenga la estructura de grafo exigida y referencias válidas.

El nombre `importJson()` se refiere a la representación de datos del grafo. Su argumento es un **array PHP ya decodificado**, por lo que también puede recibir datos procedentes de YAML. Devuelve un `Graph`, igual que la carga de JSON. Aquí, `strict: true` exige además la presentación en el idioma predeterminado y comprueba los tipos de condición conocidos y sus parámetros antes de utilizar el grafo.

Este recorrido completo importa al integrar la carga de archivos:

| Origen | Componente que lee el origen | Entrada del importador o loader de grafos | Resultado |
| --- | --- | --- | --- |
| Archivo JSON o cadena JSON | `JsonGraphLoader` | Ruta del archivo o texto JSON | `Graph` |
| Archivo YAML | `Yaml::parseFile()`, seguido de `SchemaImporter` | Array PHP pasado a `importJson()` | `Graph` |
| Archivo JSON o YAML comprobado con la CLI | La CLI lee y analiza el documento, y después llama a `SchemaImporter` | Array PHP decodificado | Informe de validación |

Por tanto, tu aplicación se encarga del paso de análisis de YAML cuando lo carga mediante PHP. La CLI ya realiza ese paso en sus comandos para archivos.

## Conservar los tipos al editar

Una representación puede tener una sintaxis válida y aun así cambiar el significado del grafo. Para la condición de práctica, estos valores YAML son diferentes:

```yaml
value: true
```

```yaml
value: "true"
```

El primero se convierte en un booleano; el segundo, en una cadena. La comparación `==` de la regla `context_value` exige que coincidan el valor y el tipo. Si tu aplicación aporta el booleano `true`, sólo la primera condición habilita la práctica. La versión entre comillas es una condición válida que plantea otra comparación, así que la validación no puede deducir que querías un booleano.

Los IDs de nodos y aristas también tienen tipos. Mantén `root_node_id: 10` y `edge_id: 102` como enteros. Poner un ID entre comillas lo convierte en una cadena y puede hacer que falle la validación del grafo.

Cuando un archivo no carga, localiza primero qué etapa lo ha rechazado:

| Problema | Dónde se detecta | Qué corregir |
| --- | --- | --- |
| Sintaxis JSON inválida | Decodificación de JSON en el loader | Reparar el JSON, por ejemplo una coma ausente o una coma final sobrante. |
| Sintaxis YAML inválida | Análisis de Symfony YAML | Reparar la estructura YAML o las comillas. |
| Un documento válido dirige una arista hacia un nodo inexistente | Importación y validación del grafo | Corregir la referencia o añadir el nodo previsto. |
| Una condición contiene `"true"` y la aplicación aporta `true` | Puede cargar correctamente y evaluarse de otra manera | Hacer coincidir el tipo del valor declarado con el del contexto de la aplicación. |

En PHP, los errores de sintaxis YAML proceden de su parser; los errores del grafo proceden de ExecKernel después del análisis. Mantener esa distinción al gestionar los errores ayuda a quien edita a corregir la parte adecuada de la definición.

## Validar cualquiera de los archivos con la CLI

La CLI admite ambos formatos y aplica validación estricta del grafo con `validate`:

```bash
vendor/bin/execkernel validate learning-path.json --json
vendor/bin/execkernel validate learning-path.yaml --json
```

Los dos archivos completos producen un resultado satisfactorio con tres nodos, dos aristas, dos nodos terminales y ninguna advertencia. En el informe JSON, `ok: true` confirma el resultado y `summary` contiene esas cantidades. Los comandos devuelven el código de salida `0`.

Esta comprobación revisa la definición antes de que la aplicación inicie un recorrido. No determina si la decisión de negocio expresada por una condición es la que querías definir. [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) explica cómo pasar de un diagnóstico a una corrección.

## Definiciones completas equivalentes

Descarga [learning-path.json](https://docs.execkernel.org/examples/graphs/learning-path.json) o [learning-path.yaml](https://docs.execkernel.org/examples/graphs/learning-path.yaml). Los archivos describen el mismo grafo completo, incluidos ambos idiomas y los resultados terminales.

[load-learning-path.php](https://docs.execkernel.org/examples/graphs/load-learning-path.php) contiene los dos caminos de carga anteriores y compara las definiciones resultantes. Para ejecutarlo en un proyecto Composer existente, coloca el programa y ambos archivos de datos junto a `vendor/`. Su resultado confirma que describen el mismo grafo de tres nodos y dos aristas. El programa es un ejemplo breve de carga; tu aplicación puede utilizar el `Graph` resultante en su código habitual de ejecución.

Para consultar el contrato completo de campos, acude al [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/). Si prefieres escribir la definición con declaraciones como `node`, `edge` y `when`, consulta [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/).
