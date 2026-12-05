---
title: "Análisis y optimización de grafos"
description: "Analiza un grafo, interpreta los hallazgos de estructura y reglas y verifica una simplificación deliberada antes de publicarla."
---

El análisis de grafos te ayuda a revisar una definición antes de que tu aplicación empiece a utilizarla. Puede señalar problemas estructurales, condiciones repetidas y combinaciones de reglas integradas que merecen atención. Tu equipo decide después si modifica la definición y comprueba que el grafo revisado sigue tomando las decisiones previstas.

El comando `optimize` genera un informe y conserva el archivo de entrada. Su exploración estructural también indica qué ha examinado. Leer ese alcance forma parte de interpretar el resultado: una rama que no se ha explorado y una elección imposible son hallazgos distintos.

## Elige la comprobación según tu pregunta

Las herramientas responden a preguntas diferentes, aunque examinen el mismo grafo:

| Herramienta o sección del informe | Qué examina | Cómo utiliza el resultado tu equipo |
| --- | --- | --- |
| `validate` | Si el loader y sus reglas de validación pueden aceptar la definición. | Corrige una entrada inválida antes de tratarla como un grafo utilizable. |
| `GraphScanner` / `structure` | Nodos, conexiones y algunas comprobaciones de metadatos. | Localiza hallazgos estructurales y distingue información de presentación opcional de problemas bloqueantes. |
| `RulesInspector` / `semantic` | Parámetros y relaciones de las condiciones integradas compatibles. | Investiga predicados repetidos, parámetros inválidos o condiciones cuya incompatibilidad puede demostrarse. |
| `Simulator` / `simulation` y `dynamic` | Una exploración acotada de las conexiones del grafo. | Examina los caminos recorridos y si la exploración terminó. |

`OptimizerRunner` reúne las tres últimas comprobaciones en un informe. La CLI carga la definición JSON antes de ejecutarlas, por lo que un error del loader puede detener el comando antes de que exista un informe del optimizador. Empieza por [Validación y diagnóstico de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) si la carga ya está fallando.

El inspector de reglas no ejecuta los handlers de reglas personalizadas. Un hallazgo que indica que su semántica no se ha analizado te remite a comprobarlas con la integración configurada de tu aplicación. No demuestra que vayan a permitir o rechazar una elección durante la ejecución.

## Localiza una condición repetida

Retomaremos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` ofrece una guía mediante la arista `101`, que termina en el nodo `20`, y práctica mediante la `102`, que termina en el `30`. La práctica exige que el valor de contexto `practiceEnabled` sea `true`.

El [ejemplo anterior al cambio](https://docs.execkernel.org/examples/production/analysis-learning-before.json) utiliza el código de grafo `learning-path-analysis` y repite esa misma condición integrada dos veces en la arista `102`. Los dos predicados preguntan exactamente lo mismo. Quitar uno es una posible simplificación, siempre que comprobemos el comportamiento resultante.

Utiliza la CLI disponible en tu proyecto PHP, como explica [Flujos de trabajo con la línea de comandos](https://docs.execkernel.org/es/integration/command-line-workflows/). Los siguientes comandos suponen que has descargado el archivo en el directorio actual:

```bash
php vendor/bin/execkernel validate analysis-learning-before.json --json
```

La validación termina correctamente: el grafo tiene tres nodos, dos aristas y dos terminales. Un predicado redundante no hace que esta definición sea inválida. Ahora solicita el informe de análisis:

```bash
php vendor/bin/execkernel optimize \
  --graph=analysis-learning-before.json \
  --mode=strict \
  --max-paths=1000 \
  --max-work=10000 > analysis-before-report.json
```

`--graph` selecciona la definición. `--mode=strict` elige la política de salida; no cambia el grafo ni los hallazgos. Los dos límites acotan la exploración estructural, que interpretaremos más adelante. El shell guarda la salida estándar como JSON; elige un nombre de informe nuevo porque `>` puede reemplazar un archivo existente.

El [informe completo obtenido](https://docs.execkernel.org/examples/production/analysis-before-report.json) contiene este hallazgo semántico:

```json
{
  "code": "OPT-SEM-003",
  "severity": "INFO",
  "message": "Repeated identical built-in condition.",
  "edgeId": 102,
  "conditionIndex": 1,
  "rule": "context_value",
  "firstConditionIndex": 0
}
```

Los índices empiezan en cero dentro de las condiciones de esa arista. Aquí, la condición `1` repite la condición `0` de la arista `102`. La ubicación te dice qué revisar; `INFO` indica que es una observación que debes valorar, no un error bloqueante.

El comando termina con código `0`, mientras el resumen contiene `infos: 1`. Una salida correcta no significa, por tanto, que el informe esté vacío. La revisión debe leer los hallazgos que importan para el cambio que estás preparando.

![El grafo de aprendizaje conserva sus dos rutas. La arista 102 tiene dos veces la misma condición practiceEnabled antes del cambio y una después; el hallazgo informativo señala esa repetición.](../../assets/production/cards-08/analysis-repeated-condition-es.svg)

## Realiza y comprueba el cambio deliberado

La [definición revisada](https://docs.execkernel.org/examples/production/analysis-learning-after.json) elimina únicamente la segunda condición idéntica. Su array `conditions` completo queda así:

```json
[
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
```

El cambio conserva el requisito de la práctica. No la habilita para todo el mundo ni elimina la responsabilidad de tu aplicación de aportar el contexto correcto. Ejecuta el mismo análisis sobre el archivo revisado:

```bash
php vendor/bin/execkernel optimize \
  --graph=analysis-learning-after.json \
  --mode=strict \
  --max-paths=1000 \
  --max-work=10000 > analysis-after-report.json
```

El [resultado obtenido después del cambio](https://docs.execkernel.org/examples/production/analysis-after-report.json) tiene cero errores, avisos y hallazgos informativos. Eso confirma que desapareció la repetición detectada. Para comprobar el comportamiento de la aplicación, también ejecutamos la arista `102` con los dos valores de contexto pertinentes:

| Contexto aportado por la aplicación | Antes | Después |
| --- | --- | --- |
| `practiceEnabled: false` | Elección rechazada; el estado permanece en el nodo `10`. | Mismo rechazo y estado. |
| `practiceEnabled: true` | Elección aceptada; se devuelve el terminal `30`. | Mismo terminal y estado. |

En este predicado integrado, repetir la evaluación no añade una condición nueva. Los resultados observados respaldan eliminarla. No demuestran una mejora de latencia; mídela por separado si la necesitas. No apliques el mismo razonamiento sin revisar handlers personalizados cuyo comportamiento o efectos deba conocer tu aplicación.

Después de revisar la definición y los casos de ejecución relevantes, sigue [Pipeline de actualización y publicación de grafos](https://docs.execkernel.org/es/state/upgrade-publication-pipeline/) para introducir la revisión. Un informe del optimizador no publica un grafo ni migra sesiones existentes.

## Interpreta la exploración como evidencia estructural

Los dos informes completos contienen estos campos:

```json
{
  "analysis_kind": "structural_edge_unique_paths",
  "complete": true,
  "stop_reason": null,
  "rules_evaluated": false,
  "user_probabilities": false,
  "paths": 2
}
```

El simulador recorre las conexiones declaradas en un orden determinista de profundidad. Dentro de un camino no vuelve a recorrer la misma arista. Cuenta los caminos que terminan en terminales o en puntos desde los que esa exploración no puede continuar. Así acota la exploración de ciclos sin representar las decisiones de una persona real.

Los dos caminos de este ejemplo son las rutas hacia los terminales `20` y `30`. Se cuentan aunque la práctica no esté disponible para una sesión concreta. El simulador no evalúa el contexto de la sesión, no llama a handlers personalizados ni asigna probabilidades a las elecciones.

Los campos `node_visits`, `terminal_hits` y `abandonment_rates` describen esta exploración. En particular, `abandonment_rates` se refiere a finales sin continuación dentro de los caminos explorados. No mide abandono de usuarios. Para responder preguntas sobre la actividad de tu aplicación, recoge eventos confirmados mediante [Flow Analytics Events](https://docs.execkernel.org/es/production/flow-analytics-events/).

### Reconoce un resultado parcial

Ejecuta el grafo revisado dejando espacio para un único camino completo:

```bash
php vendor/bin/execkernel optimize \
  --graph=analysis-learning-after.json \
  --mode=strict \
  --max-paths=1 \
  --max-work=10000
```

Esta ejecución termina con código `0` e informa de `OPT-DYN-002` con severidad `INFO`. Sus campos relevantes son:

```json
{
  "complete": false,
  "stop_reason": "max_paths",
  "paths": 1,
  "node_visits": {"10": 1, "20": 1, "30": 0}
}
```

El nodo `30` tiene cero visitas porque el límite detuvo la exploración antes de llegar a esa rama. El resultado no demuestra que sea inalcanzable. Si tu proceso de revisión exige una exploración completa, comprueba expresamente `simulation.complete`; el modo estricto por sí solo no convierte ese hallazgo informativo en un fallo.

`--max-work` limita el contador de trabajo de la exploración, que incluye las aristas inspeccionadas y las entradas a marcos del recorrido. No es un timeout en milisegundos. Ambos límites aceptan enteros entre `1` y `1000000`; los valores predeterminados son `1000` caminos y `100000` unidades de trabajo. Elige límites finitos adecuados al grafo y examina `stop_reason` cuando se alcancen.

## Utiliza la política de salida con intención

Cuando el grafo se ha cargado correctamente, el informe y la política elegida determinan el resultado:

| Hallazgos | Modo estricto | Modo permisivo |
| --- | --- | --- |
| Al menos un `FATAL` | Código `2`. | Código `2`. |
| `ERROR`, sin hallazgos fatales | Código `1`. | Código `0`. |
| `WARN`, sin errores | Código `0` por defecto; `1` si se supera la tolerancia de avisos configurada. | Código `0`. |
| Solo `INFO`, o ningún hallazgo | Código `0`. | Código `0`. |

Utiliza `--block-warnings` para rechazar cualquier aviso en modo estricto o `--max-warnings=N` para admitir una cantidad determinada; las dos opciones son excluyentes. Los fallos de entrada, uso o ejecución interna tienen su propio tratamiento en la CLI, descrito en [Comandos, opciones y códigos de salida de la CLI](https://docs.execkernel.org/es/reference/cli-commands/).

Tu aplicación también puede construir un `OptimizerRunner` y registrar una implementación de `OptimizerRulePluginInterface` para añadir comprobaciones. Ese plugin analiza el grafo y devuelve hallazgos; tu equipo define lo que significan. Conserva juntos el informe, el cambio propuesto y sus comprobaciones de comportamiento para que la revisión pueda valorar la mejora concreta.
