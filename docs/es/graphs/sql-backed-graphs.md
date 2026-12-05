---
title: "Grafos respaldados por SQL"
description: "Guarda una definición completa en SQL, cárgala por su código y diagnostica referencias incoherentes."
---

Un grafo respaldado por SQL guarda su definición en varias tablas: un registro identifica el grafo y los registros asociados describen sus nodos, aristas, condiciones, textos y salidas terminales. `SqlGraphRepository` lee esos registros como una definición completa. Después, `SqlGraphLoader` comprueba la definición y construye el `Graph` que tu aplicación entrega al motor.

Este origen resulta útil cuando tu aplicación gestiona las definiciones de grafos en una base de datos. Tu aplicación crea y actualiza los registros; el repositorio proporciona el camino de lectura. La selección sigue siendo un código de grafo, por lo que cambiar dónde se guarda la definición no exige cambiar cómo tu aplicación la inicia o navega.

Esta guía retoma **learning-path**, presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Su nodo raíz `10` ofrece **Leer la guía** mediante la arista `101` hacia el terminal `20`, y **Practicar en el navegador** mediante la arista `102` hacia el terminal `30`. La segunda opción requiere `practiceEnabled: true`. La [definición JSON](../../examples/graphs/learning-path.json) también contiene datos de presentación en inglés y español y las salidas de ambos terminales.

## Cómo se reparte la definición entre las tablas

El código canónico es `learning-path`. SQL también necesita una clave entera para el registro de `graphs`; este ejemplo le asigna `id = 1`. Cada registro hijo utiliza `graph_id = 1` para pertenecer a esa definición. Esta clave de almacenamiento es independiente de los IDs de nodo `10`, `20` y `30`, y de los IDs de arista `101` y `102`.

| Tabla | Datos guardados en este ejemplo |
| --- | --- |
| `graphs` | Código `learning-path`, raíz `10`, idioma predeterminado `en` e idiomas admitidos `en` / `es`. |
| `graph_nodes` | Tres nodos y sus indicadores de terminal. |
| `graph_edges` | Dos aristas, cada una con los IDs de sus nodos de origen y destino. |
| `graph_edge_conditions` | La condición `context_value` de la arista `102`. |
| `graph_node_metadata` | Seis registros: un título y los datos de presentación asociados a cada nodo en cada idioma. |
| `graph_edge_labels` | Cuatro registros: una etiqueta para cada arista en cada idioma. |
| `graph_terminal_outputs` | Cinco registros: contenido y enlaces traducidos para el nodo `20`, y una redirección sin idioma específico para el nodo `30`. |
| `graph_webhooks`, `graph_node_webhooks`, `graph_edge_webhooks` | Ningún registro en este ejemplo. Las tablas siguen formando parte del esquema completo. |

![Relaciones SQL de learning-path: los valores graph_id de las tablas hijas apuntan a graphs.id, mientras que el cargador comprueba las referencias de raíz, nodo y arista dentro del grafo seleccionado.](../../assets/graphs/cards-03/sql-definition-es.svg)

Las conexiones continuas de la figura son claves foráneas declaradas por el esquema SQL. Las flechas discontinuas representan referencias que se comprueban al cargar el grafo. En particular, `from_node_id` y `to_node_id` deben identificar nodos del mismo grafo. Aceptar un registro en la base de datos no demuestra por sí solo que esos nodos existan.

Cada tabla hija también tiene `sort_order`. Este campo conserva el orden de su colección cuando el repositorio reconstruye la definición. Utiliza valores no negativos y únicos dentro de esa tabla para el grafo: las cuatro etiquetas usan `0`, `1`, `2`, `3`, contando ambos idiomas. No reinicies el orden de etiquetas para cada arista o idioma. Otro grafo puede reutilizar los IDs de nodo y arista porque su identidad queda delimitada por `graph_id`.

La representación SQL añade algunos detalles de almacenamiento. Los indicadores de terminal son `0` o `1`; el repositorio los convierte en booleanos. Los idiomas, los parámetros de las condiciones y `extras` se guardan como texto JSON en sus columnas correspondientes. Cada registro de metadatos requiere un `id` entero; el ejemplo SQL completo utiliza los IDs del `1` al `6` para los seis registros traducidos. El [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/) detalla los campos y sus restricciones.

## Prepara una conexión y el esquema completo

El procedimiento siguiente utiliza SQLite mediante PDO. Parte de una aplicación PHP que ya tiene ExecKernel instalado y su autoloader de Composer cargado. El entorno PHP necesita `pdo_sqlite`; [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/) explica la preparación del paquete.

Comienza con un archivo de base de datos nuevo. Estas rutas son relativas a la raíz de tu aplicación:

```php
$pdo = new PDO('sqlite:learning-graphs.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$schema = file_get_contents(
    'vendor/execkernel/execkernel/'
    . 'Infrastructure/Repository/schema/sqlite.sql',
);
$pdo->exec($schema);
```

PDO abre o crea la base de datos SQLite. El repositorio requiere el modo de excepciones, y el pragma activa las comprobaciones de claves foráneas declaradas en SQLite. Aplica el esquema una vez al preparar una base de datos nueva. En una aplicación existente, incorpóralo a su preparación o migración de base de datos.

Utiliza el esquema completo incluido en el paquete, con las tablas de webhooks que aquí quedan vacías. El repositorio lee todas las colecciones necesarias para obtener un grafo completo; crear únicamente `graphs`, `graph_nodes` y `graph_edges` dejaría incompleto ese camino de lectura.

## Guarda la definición del ejemplo

El archivo completo [learning-path.sql](../../examples/graphs/learning-path.sql) contiene los registros correspondientes a la definición JSON. Sus registros estructurales muestran cómo se relacionan la clave del grafo, el orden de la colección y los IDs internos del grafo:

```sql
INSERT INTO graphs
    (id, code, root_node_id, default_lang, allowed_langs)
VALUES
    (1, 'learning-path', 10, 'en', '["en","es"]');

INSERT INTO graph_nodes
    (graph_id, sort_order, id, is_terminal)
VALUES
    (1, 0, 10, 0),
    (1, 1, 20, 1),
    (1, 2, 30, 1);

INSERT INTO graph_edges
    (graph_id, sort_order, id, from_node_id, to_node_id)
VALUES
    (1, 0, 101, 10, 20),
    (1, 1, 102, 10, 30);
```

Por ejemplo, el último registro pertenece al grafo `1`, ocupa la posición `1` en su colección de aristas y define la arista `102` desde el nodo `10` hasta el nodo `30`. La condición utiliza ese ID de arista:

```sql
INSERT INTO graph_edge_conditions
    (graph_id, sort_order, edge_id, rule, params)
VALUES
    (1, 0, 102, 'context_value',
     '{"key":"practiceEnabled","operator":"==","value":true}');
```

Cuando el repositorio lee `params`, decodifica ese JSON en el array de parámetros utilizado por la condición. El booleano `true` sigue siendo un booleano. Las etiquetas y los metadatos utilizan el mismo patrón de asociación mediante `edge_id` o `node_id`, con `lang` para seleccionar la traducción.

Los bloques SQL anteriores explican una parte de los datos. Importa **el archivo completo una sola vez** para incluir también la presentación y las salidas terminales:

```php
$rows = file_get_contents(__DIR__ . '/learning-path.sql');

$pdo->beginTransaction();
try {
    $pdo->exec($rows);
    $pdo->commit();
} catch (Throwable $exception) {
    $pdo->rollBack();
    throw $exception;
}
```

Aquí, `learning-path.sql` está junto al archivo PHP que realiza la importación. La transacción mantiene unida la inserción. Termina esa transacción de escritura antes de cargar: el repositorio necesita abrir su propia transacción de lectura para obtener una definición coherente.

## Selecciona y carga el grafo

Conecta el PDO preparado al repositorio y entrega ese repositorio al cargador:

```php
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

$repository = new SqlGraphRepository($pdo);
$loader = new SqlGraphLoader($repository);

$graph = $loader->load('learning-path');
```

El repositorio selecciona `graphs.code`, lee las colecciones de su clave entera, convierte los valores almacenados a los tipos esperados y conserva su `sort_order`. El cargador comprueba la definición reunida y devuelve un `Graph`. En este ejemplo, `$graph->rootNodeId` vale `10`, `nodesById` contiene tres nodos y `edgesById` contiene dos aristas.

Utiliza el código string para la selección habitual desde tu aplicación. Por compatibilidad, `load(1)` selecciona la clave SQL entera. Un string numérico busca primero un `code` exacto; solo cuando ese código no existe, el adaptador SQL lo intenta como ID entero. Utilizar `'learning-path'` deja clara la identidad solicitada.

Tu aplicación ya puede entregar `$graph` al motor igual que haría con un grafo cargado desde un archivo. El bloque común de ejecución se desarrolla en [Cargadores y repositorios de grafos](https://docs.execkernel.org/es/graphs/loaders-repositories/). Con el idioma `es` y el contexto `['practiceEnabled' => true]`, el ejemplo completo muestra:

```text
learning-path: root=10, nodes=3, edges=2
¿Cómo quieres aprender?
101: Leer la guía [available]
102: Practicar en el navegador [available]
```

La primera línea resume la definición reconstruida. Las siguientes proceden del payload inicial del motor: el título, las etiquetas y la disponibilidad que tu aplicación puede presentar.

El programa completo [load-learning-path-sqlite.php](../../examples/graphs/load-learning-path-sqlite.php) contiene la conexión, la preparación del esquema, la importación, la carga y la llamada al motor explicadas aquí. Consérvalo junto a `learning-path.sql` y ejecútalo desde la raíz de tu aplicación, utilizando un nombre de base de datos nuevo:

```bash
php examples/load-learning-path-sqlite.php learning-graphs.sqlite es
```

En este comando, `examples/` es el directorio donde has colocado las dos descargas. El programa rechaza sobrescribir un archivo de base de datos existente. Tras la preparación inicial, las peticiones habituales de tu aplicación solo necesitan la conexión y el código de carga; no vuelven a crear el esquema ni a insertar la definición.

## Examina la validación y corrige una referencia rota

Una llamada satisfactoria a `SqlGraphLoader::load()` ya ha comprobado la definición. Si tu aplicación necesita las advertencias de validación como datos, utiliza el repositorio y conserva expresamente el cargador intermedio de arrays:

```php
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

$definition = $repository->fetch('learning-path');
$inspectionLoader = new ArrayGraphLoader($definition);

$graph = $inspectionLoader->load('learning-path');
$warnings = $inspectionLoader->validationResult()->toArray();
```

Este es un camino de carga alternativo para examinar el resultado; realiza la misma construcción a partir de arrays que utiliza `SqlGraphLoader`. Con el ejemplo completo, `$warnings` vale `[]`. Las advertencias quedan disponibles después de una carga satisfactoria; un error estructural interrumpe la carga con una excepción.

Supón que un registro importado apunta por error la arista `102` al nodo `999`:

```sql
UPDATE graph_edges
SET to_node_id = 999
WHERE graph_id = 1 AND id = 102;
```

La base de datos puede aceptar este cambio porque la clave foránea del esquema comprueba `graph_id`, mientras que el cargador comprueba la referencia al extremo de la arista. La siguiente llamada a `load('learning-path')` lanza `InvalidGraphStructureException` con `ekCode = EK-SEC-LOD-001`. Su `context` identifica la referencia incorrecta:

```json
{
  "edge_id": 102,
  "from": 10,
  "to": 999,
  "validation_ek_code": "EK-GRAPH-010"
}
```

Así, tu aplicación puede identificar qué arista ha fallado y qué extremo debe comprobar. En el ejemplo, el destino previsto es el nodo `30`, por lo que la corrección es:

```sql
UPDATE graph_edges
SET to_node_id = 30
WHERE graph_id = 1 AND id = 102;
```

La carga vuelve a completarse después de esa corrección. Conservar `graph_id = 1` en la actualización importa: otro grafo también puede tener una arista numerada como `102`.

Otros fallos apuntan a problemas de preparación distintos:

| Síntoma o diagnóstico | Qué comprobar |
| --- | --- |
| Grafo no encontrado | El código solicitado debe existir exactamente en `graphs.code`. |
| `reason: sql_graph_read_failed` | Comprueba el esquema completo, el acceso de la conexión y el estado SQL informado por la excepción. |
| JSON inválido, con un campo como `condition.params` | Guarda la estructura JSON que espera esa columna; por ejemplo, `params` debe decodificarse a un array PHP con los parámetros de la condición, no a `null`. |
| `sort_order` duplicado o inválido | Utiliza posiciones distintas y no negativas para ese grafo dentro de cada tabla hija. |
| `reason: graph_snapshot_requires_own_transaction` | Termina la transacción de tu aplicación antes de leer la definición o utiliza otra conexión para leer grafos. |
| `reason: graph_repository_requires_pdo_exception_mode` | Configura `PDO::ATTR_ERRMODE` como `PDO::ERRMODE_EXCEPTION`. |

Para la validación más allá de estos casos propios de SQL, continúa en [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/).

## Utilizar el esquema de MySQL

El repositorio admite los drivers PDO `sqlite` y `mysql`. Para MySQL, prepara la conexión y aplica `Infrastructure/Repository/schema/mysql.sql` del paquete en lugar del esquema SQLite. Sus tablas utilizan InnoDB y el código del grafo usa comparación binaria para conservar una identidad exacta.

El repositorio abre una transacción de solo lectura con aislamiento `REPEATABLE READ` para su lectura en MySQL, de modo que pueda reunir la definición de forma coherente entre las tablas. Requiere el mismo modo de excepciones y disponer de su propia transacción. El pragma y la cadena de conexión anteriores corresponden al camino SQLite; el código que construye `SqlGraphRepository`, `SqlGraphLoader` y selecciona el grafo sigue siendo el mismo.

Estas tablas guardan definiciones de grafos. No conservan el nodo actual, el contexto ni el historial de una persona; elige un [almacén de sesiones y su modo de persistencia](https://docs.execkernel.org/es/state/session-stores/) cuando tu aplicación necesite reanudar ejecuciones.
