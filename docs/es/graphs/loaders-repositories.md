---
title: "Cargadores y repositorios de grafos"
description: "Elige el origen de una definición y conecta la carga desde archivos o SQL con el mismo código de tu aplicación."
---

Un cargador de grafos transforma una definición procedente de un array, un archivo o una base de datos en el objeto `Graph` que utiliza ExecKernel para ejecutar un proceso. Tu aplicación elige el origen al configurar el cargador. Una vez cargado el grafo, el motor recibe el mismo tipo de objeto, por lo que el código que inicia una sesión y presenta sus opciones puede seguir siendo el mismo.

Un repositorio se encarga de leer los datos almacenados. El contrato `GraphRepositoryInterface::fetch()` devuelve un array con una definición completa. Después, un cargador construye los nodos, las aristas y los datos asociados, comprueba su coherencia y devuelve un `Graph`. En la implementación SQL, `SqlGraphRepository` lee los registros y `SqlGraphLoader` pasa esa definición por `ArrayGraphLoader`.

## Elige el cargador según el origen

La elección depende de dónde guarda tu aplicación las definiciones y de qué datos tiene ya en memoria.

| Implementación | Entrada | Uso adecuado |
| --- | --- | --- |
| `ArrayGraphLoader` | Un array con una definición normalizada, entregado al constructor; `load()` recibe la identidad esperada. | Tu código PHP ya dispone de la definición como datos. |
| `JsonGraphLoader` | Una cadena JSON o la ruta a un archivo JSON, pasada a `load()`. | Importar un documento JSON concreto. |
| `DslGraphLoader` | Texto FlowDSL o la ruta a un archivo `.dsl` / `.flowdsl`. | Cargar una definición escrita en [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/). |
| `LocalGraphLoader` | Un directorio configurado o un mapa de arrays de definición; `load()` selecciona un grafo por su código. También acepta directamente la ruta de un archivo. | Tu aplicación selecciona definiciones con nombre distribuidas con sus archivos o conservadas en memoria. |
| `SqlGraphLoader` con `SqlGraphRepository` | Un repositorio construido con una conexión PDO; `load()` selecciona un grafo almacenado. | Tu aplicación guarda las definiciones en las tablas SQL admitidas. |

Si tienes un directorio de archivos JSON versionados, `LocalGraphLoader` permite que el resto de tu aplicación mantenga una selección estable como `load('learning-path')`. El origen de base de datos resulta útil cuando tu aplicación ya gestiona los datos del grafo en tablas. El repositorio SQL lee esas tablas; tu aplicación aporta la conexión, el esquema y los registros.

El array que espera `ArrayGraphLoader` utiliza campos como `graph_code`, `root_node_id` e `is_terminal`. Cada representación debe llegar al cargador que la entiende: `JsonGraphLoader` interpreta JSON y `DslGraphLoader` interpreta FlowDSL. YAML pasa por el parser y el camino de importación explicados en [Definiciones de grafos en JSON y YAML](https://docs.execkernel.org/es/graphs/json-yaml/).

En `LocalGraphLoader`, el parámetro del constructor llamado `graphRepository` es un mapa PHP de arrays de definición. Es distinto del objeto `GraphRepositoryInterface` que acepta `SqlGraphLoader`. Si configuras tanto un directorio como un mapa en memoria, los archivos que coincidan tienen prioridad.

## Selecciona el mismo grafo desde archivos o SQL

La comparación siguiente retoma **learning-path**, presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, una persona puede elegir **Leer la guía** mediante la arista `101`, o **Practicar en el navegador** mediante la arista `102`. Las dos opciones llevan a los terminales `20` y `30`. Una condición en `102` exige que `practiceEnabled` sea `true`.

Los ejemplos suponen que el autoloader de Composer de ExecKernel ya está cargado. La definición de origen está disponible en [learning-path.json](../../examples/graphs/learning-path.json); la versión SQL se prepara en [Grafos respaldados por SQL](https://docs.execkernel.org/es/graphs/sql-backed-graphs/).

### Desde un directorio

Supón que el directorio `graphs/` de tu aplicación contiene `learning-path.json`. Configura ese directorio como origen:

```php
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$loader = new LocalGraphLoader(
    basePath: __DIR__ . '/graphs',
);
```

El cargador ya puede resolver un código de grafo dentro de ese directorio. Tu aplicación selecciona el grafo por su nombre; no necesita construir una ruta nueva en cada llamada.

### Desde SQL

Para el origen de base de datos, `$pdo` es una conexión a la base de grafos ya preparada, en modo de excepciones y sin una transacción abierta. La [guía de SQL](https://docs.execkernel.org/es/graphs/sql-backed-graphs/) explica cómo crear esa conexión y rellenar las tablas.

```php
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

$repository = new SqlGraphRepository($pdo);
$loader = new SqlGraphLoader($repository);
```

El repositorio sabe reconstruir la definición almacenada. El cargador utiliza esa definición para construir el grafo. Configurar estos objetos todavía no lee ningún grafo; la lectura ocurre cuando tu aplicación llama a `load()`.

### Carga y utiliza la definición

Con cualquiera de las dos configuraciones, la selección es idéntica:

```php
$graph = $loader->load('learning-path');
```

En el origen de directorio, esta llamada selecciona `learning-path.json` y comprueba que su código interno sea `learning-path`. En SQL, selecciona el registro cuyo `code` es `learning-path` y lee sus colecciones asociadas. El objeto devuelto tiene el nodo raíz `10`, tres nodos, dos aristas y sus condiciones, textos traducidos y salidas terminales.

Ese objeto puede entregarse directamente al motor. Este bloque común inicia el grafo en español con la práctica habilitada:

```php
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build();

$result = $engine->start(
    $graph,
    'es',
    new Context(['practiceEnabled' => true]),
);

$title = $result->payload['title'];
$options = $result->payload['edges'];
```

Tu aplicación recibe el título **¿Cómo quieres aprender?**. Las dos entradas de `$options` contienen la misma información con cualquiera de los dos orígenes:

| ID de arista | `labels[0].text` | `availability` |
| --- | --- | --- |
| `101` | Leer la guía | `available` |
| `102` | Practicar en el navegador | `available` |

Tu aplicación puede utilizar las etiquetas para sus botones y conservar el ID de cada arista para la elección posterior. La condición sigue perteneciendo al grafo: si la aplicación inicia con `practiceEnabled: false`, la arista `102` se informa como `blocked` con `enabled: false`. Cambiar el origen de los datos no cambia esa decisión.

Para la integración que rodea estas llamadas, incluida la fachada que combina carga de grafos y llamadas al motor, consulta [Integrar el motor · Factory y Facade](https://docs.execkernel.org/es/integration/engine-factory-facade/).

## Distingue el código del grafo de la ruta del archivo

Un código identifica la definición; una ruta identifica el archivo que la contiene. Esta diferencia importa cuando cambias de cargador.

Con `LocalGraphLoader`, `load('learning-path')` busca por nombre y verifica el código de la definición. Una ruta directa de archivo, incluido un nombre de archivo resuelto dentro de `basePath`, solicita ese archivo sin exigir que su nombre coincida con el código interno.

`JsonGraphLoader` y `DslGraphLoader` reciben directamente el texto o la ruta de origen. Su argumento opcional `expectedIdentity` añade una comprobación de identidad cuando tu aplicación espera una definición concreta:

```php
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$graph = (new JsonGraphLoader())->load(
    __DIR__ . '/graphs/learning-path.json',
    expectedIdentity: 'learning-path',
);
```

Utiliza el código canónico de tipo string para seleccionar grafos desde tu aplicación. Algunos adaptadores también aceptan un ID entero de grafo; la guía de SQL explica cómo se relaciona ese ID con el código.

Si no se puede leer el origen, la identidad no coincide o la definición contiene referencias inválidas, la carga lanza una excepción en lugar de entregar un grafo ejecutable a tu aplicación. La corrección corresponde al origen o a la definición; [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) explica cómo interpretar esos fallos.

## Cargar una definición y conservar una sesión

Un grafo cargado describe el proceso que comparten sus sesiones. Indica al motor qué nodos y aristas existen, cuáles son sus condiciones y qué textos y salidas los acompañan.

Una sesión registra una ejecución concreta: su nodo actual, contexto e historial. Volver a leer el grafo no recupera esos valores. Tu aplicación debe conservar el estado de sesión por separado si necesita continuar la ejecución anterior de una persona. La elección de JSON o SQL como origen del grafo es, por tanto, independiente del [almacén de sesiones y su modo de persistencia](https://docs.execkernel.org/es/state/session-stores/).

Si tus definiciones proceden de otro origen, el punto de extensión se explica en [Validadores y cargadores personalizados](https://docs.execkernel.org/es/extending/custom-validators-loaders/). La [referencia de interfaces PHP](https://docs.execkernel.org/es/reference/core-php-interfaces/) recoge los contratos públicos exactos.
