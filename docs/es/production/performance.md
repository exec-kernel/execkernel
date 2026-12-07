---
title: "Rendimiento y análisis de grafos"
description: "Comprueba un grafo antes de publicarlo y mide si un cambio ha reducido el rendimiento."
---

Hay dos herramientas que ayudan. `optimize` analiza un grafo y señala aspectos que conviene revisar. Las herramientas de benchmark miden cuánto tarda el motor, para que puedas comparar antes y después de un cambio.

## Analizar un grafo

Utilizando el [grafo de entrega](../getting-started/first-graph.md), supongamos que alguien añade dos veces la misma condición de disponibilidad a la entrega a domicilio. Guarda [delivery-repeated.json](https://docs.execkernel.org/examples/production/delivery-repeated.json) como `graphs/delivery-repeated.json`: el grafo sigue siendo válido, así que `validate` no protestará. `optimize` sí:

```sh
php vendor/bin/execkernel optimize --graph=graphs/delivery-repeated.json --mode=strict
```

Entre los hallazgos semánticos aparece este registro (campos seleccionados):

```json
{
  "code": "OPT-SEM-003",
  "severity": "INFO",
  "message": "Repeated identical built-in condition.",
  "edgeId": 20,
  "conditionIndex": 1,
  "rule": "context_value",
  "firstConditionIndex": 0
}
```

`optimize` nunca modifica el archivo. Elimina la condición repetida, valida la definición revisada y comprueba que tanto las elecciones permitidas como las bloqueadas siguen comportándose igual. El grafo del inicio rápido es la versión corregida.

| Nivel del hallazgo | `--mode=strict` | `--mode=permissive` |
| --- | --- | --- |
| `FATAL` | Salida 2 | Salida 2 |
| `ERROR` | Salida 1 | Salida 0 |
| `WARN` | Salida 0, salvo con `--block-warnings` o si se supera `--max-warnings` | Salida 0 |
| `INFO` | Salida 0 | Salida 0 |

Hay dos límites en lo que significa el informe. Explora la **estructura** del grafo: no evalúa tu contexto ni ejecuta reglas personalizadas, y «abandonment» se refiere a callejones sin salida, no a usuarios. Además, la exploración está limitada por `--max-paths` y `--max-work`; comprueba `simulation.complete` antes de concluir que un nodo es inalcanzable.

## Medir

Las herramientas de benchmark se encuentran en el **repositorio de código fuente** de la librería, no en una instalación normal de Composer. Utiliza un checkout de la versión que quieras medir, con sus dependencias instaladas. Desde ese checkout:

```sh
REVISION="$(git rev-parse HEAD)"
measure() {
  php benchmarks/measure.php --scenario=S1 --sessions=20 --repetitions=5 --warmup=3 \
    --mode=plain --budget-clock=null_explicit \
    --source-revision="$REVISION" --environment-id=my-machine
}
measure > measure-a.json

php bin/execkernel bench --report --measurement=measure-a.json \
  --output=report-a.md --output-json=reference.json

measure > measure-b.json
php bin/execkernel bench --compare --baseline=reference.json --report=measure-b.json
```

Los escenarios `S1` a `S4` son recorridos de tamaño y complejidad de reglas crecientes; `S5` añade almacenamiento en archivos. Ninguno mide tu base de datos ni tu infraestructura HTTP. Mídelas por separado.

| Código de salida de `--compare` | Significado |
| --- | --- |
| 0 | Dentro de la tolerancia (20% de latencia y memoria, 10% de rendimiento) |
| 1 | Regresión |
| 2 | No se pueden comparar las ejecuciones: distinto entorno, protocolo o carga |

Compara solo ejecuciones en la misma máquina y con la misma configuración, carga y protocolo de medición; la revisión de origen identifica el código medido. Repite cualquier resultado sorprendente antes de sacar conclusiones. En una máquina compartida o con mucha carga, dos ejecuciones idénticas pueden diferir notablemente.

Los **límites de ejecución** son otra cosa: umbrales de aceptación opcionales que aplica el motor cuando se configuran. Consulta [límites y circuit breakers](../guides/limits.md).
