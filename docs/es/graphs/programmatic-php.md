---
title: "Construcción programática de grafos en PHP"
description: "Construye un grafo con objetos PHP, añade presentación y condiciones, valídalo y comprueba una elección."
---

Una aplicación PHP puede crear un grafo directamente con objetos. Este camino resulta útil cuando tu código compone una definición a partir de configuración o de un catálogo de pasos. Tu aplicación construye los nodos, las conexiones y sus datos asociados; ExecKernel utiliza esa definición para evaluar las elecciones disponibles durante un recorrido.

En este tutorial retomamos el **grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/)**. Su raíz, el nodo `10`, ofrece dos elecciones: la arista `101` lleva a la guía en el terminal `20`, y la arista `102` lleva a la práctica en el terminal `30`. La opción de práctica exige que la aplicación aporte `practiceEnabled: true` en el contexto de la sesión. Construiremos esa misma definición en PHP, la comprobaremos y elegiremos una opción.

El código parte de un proyecto que ya dispone de ExecKernel y del autoloader de Composer. Consulta [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/) si necesitas preparar ese entorno. Al final encontrarás el programa completo; los fragmentos siguientes explican sus partes.

![Grafo de aprendizaje: la raíz 10 ofrece la guía mediante la arista 101 y la práctica mediante la arista 102; la práctica requiere practiceEnabled igual a true.](../../assets/graphs/cards-03/learning-path-es.svg)

## Crear los nodos y sus conexiones

`Node` identifica un punto del proceso. Su propiedad `isTerminal` marca un punto donde termina la navegación. `Edge` identifica una conexión dirigida e indica su origen y su destino.

```php
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Node;

$nodes = [
    10 => new Node(id: 10),
    20 => new Node(id: 20, isTerminal: true),
    30 => new Node(id: 30, isTerminal: true),
];

$edges = [
    10 => [
        new Edge(id: 101, fromNode: 10, toNode: 20),
        new Edge(id: 102, fromNode: 10, toNode: 30),
    ],
];
```

Las claves de `$nodes` permiten identificar cada nodo. La clave `10` de `$edges` tiene otra función: agrupa las conexiones que salen del nodo `10`. Dentro de ese grupo, `101` y `102` identifican las elecciones. Tu aplicación enviará un **ID de arista** cuando pida al motor que seleccione una opción.

Los nodos terminales no tienen conexiones de salida. Hemos creado su estructura, pero todavía faltan los títulos, los textos de las elecciones y los resultados finales que podrá presentar una aplicación.

## Dar a la aplicación títulos y textos para las elecciones

La presentación de un nodo se define con `Metadata`; el texto de una elección, con `EdgeLabel`. Ambos registros indican a qué elemento describen y en qué idioma está su texto. Así, el motor puede devolver la presentación correspondiente cuando tu aplicación solicita un payload en ese idioma.

Este es el registro de metadatos en inglés de la raíz, extraído de la definición completa:

```php
use ExecKernel\Domain\Graph\Metadata;

$rootEnglish = new Metadata(
    id: 1,
    nodeId: 10,
    lang: 'en',
    title: 'How would you like to learn?',
    description: 'Choose a guide to read or an exercise to try.',
    extras: ['screen' => 'learning-choice'],
);
```

`nodeId` asocia el título al nodo `10`. `id` identifica el propio registro de metadatos; el constructor PHP lo exige. La importación de JSON puede asignar estos IDs internos cuando se omiten. El array `extras` contiene datos de tu aplicación: aquí podría usar `screen` para elegir una vista. ExecKernel transporta ese valor con la presentación; tu aplicación decide qué significa.

Agrupa los registros por nodo y después por idioma. El registro en inglés de la raíz ocupa `$metadata[10]['en']`; los demás aportan la raíz en español y los títulos de ambos terminales:

```php
$metadata = [
    10 => [
        'en' => $rootEnglish,
        'es' => new Metadata(
            id: 2, nodeId: 10, lang: 'es',
            title: '¿Cómo quieres aprender?',
            description: 'Elige una guía para leer o un ejercicio para practicar.',
            extras: ['screen' => 'learning-choice'],
        ),
    ],
    20 => [
        'en' => new Metadata(
            id: 3, nodeId: 20, lang: 'en',
            title: 'Guide selected', extras: ['mode' => 'guide'],
        ),
        'es' => new Metadata(
            id: 4, nodeId: 20, lang: 'es',
            title: 'Guía seleccionada', extras: ['mode' => 'guide'],
        ),
    ],
    30 => [
        'en' => new Metadata(
            id: 5, nodeId: 30, lang: 'en',
            title: 'Practice selected', extras: ['mode' => 'practice'],
        ),
        'es' => new Metadata(
            id: 6, nodeId: 30, lang: 'es',
            title: 'Práctica seleccionada', extras: ['mode' => 'practice'],
        ),
    ],
];
```

Las etiquetas de las elecciones siguen el mismo patrón, empezando por el ID de arista:

```php
use ExecKernel\Domain\Graph\EdgeLabel;

$labels = [
    101 => [
        'en' => new EdgeLabel(101, 'en', 'Read the guide'),
        'es' => new EdgeLabel(101, 'es', 'Leer la guía'),
    ],
    102 => [
        'en' => new EdgeLabel(102, 'en', 'Practise in the browser'),
        'es' => new EdgeLabel(102, 'es', 'Practicar en el navegador'),
    ],
];
```

Los tres argumentos del constructor son el ID de arista, el idioma y el texto visible. Traducir ese texto mantiene los IDs de las aristas, de modo que la aplicación puede enviar `101` para elegir la guía en cualquiera de los dos idiomas. [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) desarrolla la presentación y la selección de idioma con más detalle.

## Asociar una condición a la opción de práctica

Una `Condition` indica una regla y los parámetros que esa regla evaluará. En este grafo, la regla incorporada `context_value` compara un valor aportado por la aplicación con el valor declarado en la condición.

```php
use ExecKernel\Domain\Graph\Condition;

$conditions = [
    102 => [
        new Condition(
            rule: 'context_value',
            params: [
                'key' => 'practiceEnabled',
                'operator' => '==',
                'value' => true,
            ],
        ),
    ],
];
```

La clave exterior asocia la condición a la arista `102`. `key` indica qué entrada del contexto se lee, `operator` selecciona la comparación y `value` aporta el booleano esperado. La comparación `==` de esta regla exige coincidencia de valor y tipo: la cadena `'true'` no coincide con el booleano `true`.

Crear este objeto no establece `practiceEnabled` ni evalúa la condición. Tu aplicación aporta ese valor cuando inicia o hace avanzar el recorrido; el motor evalúa la condición con ese contexto. Así, la misma definición sirve para recorridos en los que la práctica está disponible y para otros en los que no lo está.

## Describir qué devuelve cada terminal

`TerminalOutput` describe un resultado que tu aplicación puede mostrar o interpretar cuando la navegación alcanza un terminal. El terminal de la guía tiene contenido traducido seguido de un enlace. El de práctica tiene un destino de redirección compartido por ambos idiomas.

Este fragmento muestra las salidas en español de la guía y la salida común de práctica. El programa completo también contiene las salidas en inglés de la guía.

```php
use ExecKernel\Domain\Graph\TerminalOutput;

$outputs = [
    20 => [
        new TerminalOutput(
            nodeId: 20,
            type: 'content',
            lang: 'es',
            content: 'Lee la guía a tu ritmo.',
        ),
        new TerminalOutput(
            nodeId: 20,
            type: 'url',
            lang: 'es',
            url: 'https://example.org/learning/guide',
            label: 'Abrir la guía',
        ),
    ],
    30 => [
        new TerminalOutput(
            nodeId: 30,
            type: 'redirect',
            url: 'https://example.org/learning/practice',
        ),
    ],
];
```

Las claves exteriores y los valores de `nodeId` asocian las salidas con sus terminales. `type` determina qué resultado se describe; los demás campos aportan su texto o destino. Las URLs del ejemplo representan destinos que sustituirías por los de tu aplicación.

El motor devuelve estas declaraciones en el payload del terminal. Tu aplicación muestra el contenido, crea el enlace o realiza la navegación. La [guía de salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica estas opciones y su orden.

## Componer y validar el grafo

`Graph` reúne los objetos que hemos creado. En el programa completo, `$metadata` y `$outputs` contienen todos los registros en inglés y español descritos anteriormente.

```php
use ExecKernel\Domain\Graph\Graph;

$graph = new Graph(
    graphCode: 'learning-path',
    nodesById: $nodes,
    rootNodeId: 10,
    edgesFrom: $edges,
    labelsByEdge: $labels,
    metadataByNode: $metadata,
    outputsByNode: $outputs,
    conditionsByEdge: $conditions,
    defaultLang: 'en',
    allowedLangs: ['en', 'es'],
);
```

`graphCode` identifica la definición; `rootNodeId` selecciona el nodo inicial. Los parámetros de colecciones indican cómo se indexa cada tipo de dato. Por ejemplo, `edgesFrom` agrupa conexiones por su origen, mientras que `conditionsByEdge` asocia condiciones con la elección que regulan. `defaultLang` y `allowedLangs` establecen los idiomas de presentación del grafo.

El constructor comprueba la estructura al componerla: la raíz debe existir, las conexiones deben referirse a nodos existentes y cada nodo debe ser alcanzable desde la raíz y tener un camino estructural hasta un terminal. También comprueba que los registros indexados concuerden con sus claves de nodo, arista e idioma. Una definición incoherente provoca una excepción en lugar de producir un `Graph`.

Antes de utilizar la definición, aplicamos además la validación estricta del importador. Esta revisa aspectos como la presencia de títulos y etiquetas en el idioma predeterminado, los tipos de condición conocidos y sus parámetros.

```php
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$definition = (new GraphSchemaExporter())->toPayload($graph);
$importer = new SchemaImporter(strict: true);
$graph = $importer->importJson($definition);
```

`toPayload()` convierte los objetos del grafo al array que acepta el importador; no escribe un archivo. Aunque su nombre sea `importJson()`, recibe ese **array PHP**, lo valida y devuelve un `Graph`. Si falla la validación, lanza una excepción. Así, una definición construida con objetos pasa por la misma validación que los datos importados. [Validación y diagnósticos de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) explica cómo interpretar los fallos.

## Comprobar las elecciones y seleccionar una

Ya podemos comprobar qué significa este grafo para una aplicación. `ExecKernelFactory` construye un motor con sus componentes habituales. `Context` contiene los valores de la aplicación que utilizan las condiciones.

```php
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$lang = 'es';
$engine = (new ExecKernelFactory())->build();
$start = $engine->start(
    $graph,
    $lang,
    new Context(['practiceEnabled' => true]),
);
```

`start()` devuelve un `EngineResult`. Su propiedad `state` representa el recorrido en el nodo `10`; `payload` contiene el título de la raíz y las elecciones evaluadas. Con este contexto, ambas aristas tienen `enabled: true`. Si la aplicación aporta `practiceEnabled: false`, el payload sigue incluyendo la arista `102`, con `enabled: false` y `availability: 'blocked'`. La guía continúa disponible.

Para elegir la guía, pasamos la arista `101` y el estado devuelto por `start()`:

```php
$finish = $engine->choose($graph, $start->state, 101, $lang);

echo $finish->payload['title'], PHP_EOL;
echo $finish->payload['outputs'][0]['content'], PHP_EOL;
```

El nuevo resultado describe el terminal `20` y contiene el mensaje «Lee la guía a tu ritmo». El payload también incluye la salida con la URL de la guía. Hemos seleccionado una arista y consultado su resultado; una aplicación completa decidiría cómo mostrar esos valores y dónde conservar el estado del recorrido.

## Programa completo

Descarga [learning-path.php](https://docs.execkernel.org/examples/graphs/learning-path.php). Contiene el grafo completo, ambos idiomas, todas las salidas terminales, la validación y la breve ejecución anterior. Guárdalo en la raíz de tu proyecto Composer, junto a `vendor/`, y ejecuta:

```bash
php learning-path.php es
```

El programa muestra las elecciones iniciales, selecciona la guía e imprime su resultado:

```text
¿Cómo quieres aprender?
101: Leer la guía
102: Practicar en el navegador
Guía seleccionada
Lee la guía a tu ritmo.
```

Usa `en` como argumento para solicitar la presentación en inglés. Los IDs de nodo y arista se mantienen.

Si quieres mantener las definiciones en archivos de datos, continúa con [Definiciones de grafos en JSON y YAML](https://docs.execkernel.org/es/graphs/json-yaml/). La [referencia de tipos públicos de PHP](https://docs.execkernel.org/es/reference/core-php-interfaces/) recoge el resto de la API, e [Integrar el motor](https://docs.execkernel.org/es/integration/engine-factory-facade/) desarrolla la integración con una aplicación.
