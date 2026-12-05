---
title: "Rendimiento y benchmarking"
description: "Mide una carga definida, conserva su protocolo y entorno y compara evidencia real con una referencia medida."
---

Una medición de rendimiento útil responde a una pregunta concreta: ¿cuánto trabajo requiere esta operación en estas condiciones? En una integración con ExecKernel puede tratarse de evaluar una elección, completar una sesión, guardar su estado o atender una petición HTTP. Elige primero el alcance para que el resultado describa el trabajo que importa a tu aplicación.

ExecKernel incluye un programa de medición secuencial que registra muestras de cada operación y comprueba que las sesiones terminan correctamente. Puede convertir esas muestras en una referencia medida y comparar una ejecución posterior con ella. Esta guía recorre ese procedimiento y muestra después por qué una ejecución con otro protocolo debe mantenerse separada.

## Define el trabajo antes de medir

El programa `benchmarks/measure.php` ofrece cinco escenarios:

| Escenario | Trabajo que realiza |
| --- | --- |
| `S1` | Un grafo pequeño, con nueve transiciones hasta su terminal. |
| `S2` | Un camino más largo por el grafo mediano. |
| `S3` | Un grafo mayor y un recorrido de sesión más largo. |
| `S4` | Un camino con un conjunto más exigente de condiciones integradas. |
| `S5` | El camino mediano con guardado/carga en el sistema de archivos local y publicación después de cada guardado confirmado. |

Cada escenario sigue su camino declarado y verifica los nodos devueltos, los tipos de payload y el historial completo. Una ejecución fallida o incompleta no sirve como evidencia válida de medición. `S1`–`S4` no incluyen un almacén de sesión; `S5` mide la integración local con archivos suministrada, no tu base de datos remota ni tu despliegue HTTP.

Utiliza un escenario que responda a tu pregunta. Un grafo pequeño puede servir para comparar cambios en la ejecución, mientras que una pregunta sobre persistencia necesita incluirla en la carga. Para medir el tiempo que observa un navegador al llamar a tu API, mide ese recorrido HTTP por separado, incluyendo la red, la entrada al servicio, el tratamiento de la petición y el almacenamiento que utilizas.

## Conserva el protocolo de medición

Este procedimiento parte de un checkout del código fuente de ExecKernel con sus dependencias PHP disponibles. El programa de medición y sus grafos de prueba están en ese checkout; una aplicación que sólo utiliza la librería instalada no dispone automáticamente de las mismas herramientas de desarrollo. Consulta [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/) para la preparación y ejecuta estos comandos desde la raíz del checkout.

Registra la revisión de código y da una identidad reconocible al entorno de medición que vas a mantener fijo:

```bash
BENCHMARK_REVISION="$(git rev-parse HEAD)"
BENCHMARK_ENVIRONMENT='my-fixed-environment'
```

La revisión identifica el código que estás midiendo. Utiliza el nombre de entorno para la misma configuración de equipo o contenedor entre ejecuciones; el informe también recoge datos concretos como versión de PHP, CPU, límites y hashes del programa de medición. Identifica por separado los cambios sin commit, porque el ID de un commit no basta para describirlos.

Mide el escenario pequeño con veinte sesiones por repetición, cinco repeticiones y tres sesiones de calentamiento:

```bash
php benchmarks/measure.php \
  --scenario=S1 \
  --sessions=20 \
  --repetitions=5 \
  --warmup=3 \
  --mode=plain \
  --budget-clock=null_explicit \
  --source-revision="$BENCHMARK_REVISION" \
  --environment-id="$BENCHMARK_ENVIRONMENT" \
  > benchmark-measure-a.json
```

Las sesiones de calentamiento se ejecutan primero y no forman parte de las muestras registradas. La parte medida completa `5 × 20 = 100` sesiones. Con nueve transiciones por sesión, registra `900` muestras de transición, además de `100` muestras de inicio y `100` de sesión completa.

`plain` construye la carga sin el recolector de Prometheus. La alternativa `prometheus` incluye ese recolector y, por tanto, describe un entorno de medición distinto. Mantén el mismo modo al comparar ejecuciones.

### Separa la medición de los presupuestos de ejecución

El programa mide las duraciones transcurridas con `hrtime()`. También fija el tiempo lógico utilizado por el grafo para que las reglas temporales reciban una entrada controlada. Son funciones distintas: una mide el trabajo transcurrido y la otra hace repetibles las decisiones del grafo.

`--budget-clock` controla el cronómetro empleado para los presupuestos de ejecución del motor. `null_explicit` lo desactiva expresamente en esta carga, mientras que `monotonic` habilita un cronómetro monotónico para esos presupuestos. La medición externa de duración sigue funcionando en ambos modos. Elige el modo con intención y consérvalo en el protocolo; un umbral de presupuesto no es una latencia medida. [Presupuestos de ejecución y circuit breakers](https://docs.execkernel.org/es/execution/budgets-circuit-breakers/) explica qué hace el motor cuando alcanza sus propios límites.

## Lee la evidencia antes que el resumen

El archivo de medición utiliza el schema `execkernel.performance.v2` y `kind: measurement`. Conserva las muestras originales para recalcular los resúmenes, en lugar de dar por válido un campo de percentil aportado por otro origen.

| Campo | Qué te permite conocer |
| --- | --- |
| `source_revision` | La revisión declarada que se está midiendo. |
| `environment` | Características de PHP y del equipo, recursos, hashes de dependencias y del programa, modo del recolector y cronómetro de presupuestos. |
| `protocol` | Sesiones por repetición, repeticiones, calentamiento y alcance de la medición. |
| `workload` | Identidad del grafo, camino elegido, condiciones y modalidad de almacenamiento. |
| `start_ns`, `transition_ns`, `session_ns` | Duraciones individuales medidas, en nanosegundos. |
| `elapsed_ns` | Tiempo total medido de una repetición, utilizado para calcular el rendimiento por segundo. |
| `memory_peak_bytes`, `memory_allocated_peak_bytes` | Picos de memoria PHP usada y memoria reservada durante esa repetición. |

El generador calcula los percentiles por rango más próximo a partir de las muestras individuales y expresa las latencias en milisegundos. El rendimiento por segundo divide las transiciones o sesiones completadas entre el tiempo transcurrido medido. Ese total incluye la verificación y limpieza de la carga, por lo que no equivale simplemente al inverso de la mediana de una transición.

El pico de memoria incluye el grafo y el motor ya cargados. No mide la memoria reservada por una elección concreta.

## Crea una referencia medida

Genera un informe legible y una referencia a partir de la primera medición:

```bash
php bin/execkernel bench --report \
  --measurement=benchmark-measure-a.json \
  --output=benchmark-report-a.md \
  --output-json=benchmark-reference.json
```

El informe Markdown ayuda a revisar el resultado. La salida JSON tiene `kind: reference`: contiene los resúmenes validados, su entorno y protocolo, una huella de la evidencia y las tolerancias de comparación. Conserva la medición original junto a ella para poder examinar las muestras.

Elige nombres de salida nuevos. Estas opciones de generación del informe rechazan un archivo existente en lugar de reemplazarlo; la redirección del shell utilizada al medir funciona de otra manera y puede sobrescribir un archivo.

Una referencia es una observación que eliges como punto de comparación. No es un objetivo de nivel de servicio ni una promesa a los usuarios. Los objetivos históricos de `benchmarks/baselines.json` no son evidencia medida para este procedimiento; el comparador los rechaza como referencia medida.

## Ejecuta y compara otra medición

Repite el mismo comando, con el mismo entorno y protocolo, escribiendo un segundo archivo:

```bash
php benchmarks/measure.php \
  --scenario=S1 \
  --sessions=20 \
  --repetitions=5 \
  --warmup=3 \
  --mode=plain \
  --budget-clock=null_explicit \
  --source-revision="$BENCHMARK_REVISION" \
  --environment-id="$BENCHMARK_ENVIRONMENT" \
  > benchmark-measure-b.json
```

Compáralo después con la referencia:

```bash
php bin/execkernel bench --compare \
  --baseline=benchmark-reference.json \
  --report=benchmark-measure-b.json
```

En la [medición A registrada](https://docs.execkernel.org/examples/production/benchmark-measure-a.json) y la [medición independiente B](https://docs.execkernel.org/examples/production/benchmark-measure-b.json), estos fueron algunos resultados:

| Valor medido | A | B |
| --- | ---: | ---: |
| Sesiones completadas | 100 | 100 |
| Transiciones completadas | 900 | 900 |
| p50 de transición | 0,0719 ms | 0,0723 ms |
| p95 de transición | 0,0797 ms | 0,0803 ms |
| p99 de transición | 0,0828 ms | 0,0845 ms |
| Transiciones completadas por segundo | 12703,7 | 12552,9 |
| Pico de memoria PHP usada | 2,84 MiB | 2,84 MiB |

Son dos ejecuciones locales de la misma revisión, no el antes y el después de una optimización. Utilizaron PHP `8.3.37`, un contenedor limitado a una CPU y `256 MiB`, un límite de memoria PHP de `128M` y OPcache desactivado para CLI. Los informes conservan la CPU, el kernel, las cuotas y los hashes exactos. Los valores ilustran cómo leer evidencia comparable; la carga y el entorno de tu aplicación producirán sus propias mediciones.

Con la [referencia generada a partir de A](https://docs.execkernel.org/examples/production/benchmark-reference.json), la comparación con B terminó con código `0` y mostró:

```text
All benchmark scenarios are within baseline.
```

La referencia generada admite un aumento del `20%` en latencia, una reducción del `10%` en rendimiento por segundo y un aumento del `20%` en memoria. Son tolerancias de comparación, no límites aplicados a las sesiones en ejecución. La comprobación de latencia abarca p50, p95 y p99 de inicios, transiciones y sesiones completas; la duración máxima se conserva para inspeccionarla, pero no se utiliza como umbral de regresión.

Una comparación puede utilizar otra revisión de código para evaluar un cambio. El entorno, el protocolo y la carga deben seguir coincidiendo. Si el cambio también modifica el programa de medición o la huella de dependencias, los informes dejan de describir el mismo experimento controlado y requieren establecer una referencia por separado.

## Rechaza un protocolo distinto

Para observar ese límite, realiza una tercera medición real con diez sesiones por repetición en vez de veinte y conserva el resto de ajustes:

```bash
php benchmarks/measure.php \
  --scenario=S1 \
  --sessions=10 \
  --repetitions=5 \
  --warmup=3 \
  --mode=plain \
  --budget-clock=null_explicit \
  --source-revision="$BENCHMARK_REVISION" \
  --environment-id="$BENCHMARK_ENVIRONMENT" \
  > benchmark-measure-incompatible.json

php bin/execkernel bench --compare \
  --baseline=benchmark-reference.json \
  --report=benchmark-measure-incompatible.json
```

La [tercera medición registrada](https://docs.execkernel.org/examples/production/benchmark-measure-incompatible.json) terminó correctamente, pero su comparación devolvió código `2` con el mensaje:

```text
Incomparable benchmark protocol.
```

La ejecución es evidencia válida para su propio protocolo. No puede responder a la misma pregunta de comparación que la referencia sin cambiar esa pregunta. Consérvala como otro experimento o repite el protocolo previsto; modificar los metadatos para ocultar la diferencia eliminaría el significado de la medición.

| Resultado de comparación | Siguiente acción |
| --- | --- |
| Código `0` | Revisa la diferencia medida dentro de las tolerancias y el alcance elegidos. |
| Código `1` | Investiga las regresiones indicadas: muestras, actividad del entorno y cambio de código. |
| Código `2` | Corrige evidencia inválida o ausente, o separa entornos, protocolos y cargas incompatibles. |

Una ejecución no explica por sí sola la causa de una ralentización. Examina la distribución y las condiciones del entorno y repite un experimento controlado cuando tengas una pregunta concreta que resolver.

## Amplía el alcance cuando tu pregunta lo requiera

PHPBench puede servir para examinar componentes pequeños o cargas repetidas. Sus medias por iteración son una evidencia distinta de las muestras individuales de inicio, elección y sesión utilizadas aquí. Las herramientas de informe también admiten resúmenes compatibles de k6, Locust y métricas, pero una prueba de carga HTTP necesita describir su mezcla de peticiones, concurrencia, persistencia y entorno.

Mantén esos experimentos separados de una comparación secuencial del motor. Para investigar una petición lenta en producción, combina mediciones del alcance adecuado con [Métricas y monitorización operativa](https://docs.execkernel.org/es/production/metrics-monitoring/) y [Trazas y telemetría de errores](https://docs.execkernel.org/es/production/tracing-error-telemetry/). El resultado útil es una decisión concreta respaldada por el trabajo que has medido.
