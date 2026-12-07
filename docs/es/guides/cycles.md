---
title: "Ciclos"
description: "Vuelve a pasos anteriores sin repetir una arista."
---

Los procesos reales suelen volver atrás: un cliente lee una ayuda y regresa a las opciones. ExecKernel permite volver a un **nodo**, pero nunca recorrer dos veces la misma **arista** en una sesión. Esto te permite ofrecer una forma de volver atrás sin crear un bucle infinito.

## Probarlo

Este pequeño grafo permite leer la ayuda, volver atrás y terminar. Guarda [review-loop.json](https://docs.execkernel.org/examples/guides/review-loop.json) en `graphs/`:

```json
{
  "graph_code": "review-loop",
  "graph_id": 1002,
  "root_node_id": 1,
  "default_lang": "en",
  "allowed_langs": ["en"],
  "nodes": [{"id": 1, "is_terminal": false}, {"id": 2, "is_terminal": false}, {"id": 3, "is_terminal": true}],
  "edges": [{"id": 10, "from": 1, "to": 2}, {"id": 20, "from": 2, "to": 1}, {"id": 30, "from": 1, "to": 3}],
  "labels": [{"edge_id": 10, "lang": "en", "text": "Read help"}, {"edge_id": 20, "lang": "en", "text": "Back"}, {"edge_id": 30, "lang": "en", "text": "Finish"}],
  "metadata": [{"node_id": 1, "lang": "en", "title": "Options"}, {"node_id": 2, "lang": "en", "title": "Help"}, {"node_id": 3, "lang": "en", "title": "Done"}]
}
```

Reutiliza [engine.php](https://docs.execkernel.org/examples/guides/engine.php) de [Sesiones y contexto](sessions-and-context.md), incluido el grafo de entrega que necesita. Guarda [review-loop.php](https://docs.execkernel.org/examples/guides/review-loop.php) en el mismo proyecto. El script utiliza un grafo diferente para ir a la página de ayuda y volver, y después intenta abrir la ayuda por segunda vez:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('review-loop');
$state = $engine->start($graph, 'en', new Context([]))->state;
$state = $engine->choose($graph, $state, 10, 'en')->state;
$state = $engine->choose($graph, $state, 20, 'en')->state; // back at node 1

try {
    $engine->choose($graph, $state, 10, 'en');
} catch (CycleBreakerViolationException $e) {
    echo $e->ekCode, PHP_EOL;
}

echo $engine->choose($graph, $state, 30, 'en')->payload['title'], PHP_EOL;
```

```text
EK-SEC-CYC-001
Done
```

Ejecuta `php review-loop.php`. El segundo intento vuelve a utilizar la arista `10`, por lo que se rechaza. La sesión sigue siendo válida en el nodo `1`, donde la arista `30`, que aún no se ha utilizado, termina el proceso. En el payload, tu interfaz ya habría visto la arista `10` marcada con `"disabled_reason": "cycle_blocked"`.

## Diseñar bucles

Si un usuario debe poder visitar algo dos veces, representa la segunda visita mediante sus propias aristas. Asegúrate de que cada punto al que se puede volver sigue teniendo una salida: la validación garantiza un camino estructural hasta un terminal, pero no que una sesión concreta todavía pueda utilizarlo. Se rechazan directamente los bucles en los que una arista empieza y termina en el mismo nodo.

La protección depende del historial de la sesión, así que no lo recortes. Un bucle sin una salida utilizable puede dejar una sesión sin posibilidad de continuar; prueba los contextos y el historial reales, no solo la estructura del grafo. Si también quieres limitar el número total de transiciones, configura `FlowSecurityPolicy::maxDepth`; por defecto no hay límite.
