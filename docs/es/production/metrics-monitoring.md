---
title: "Métricas y monitorización operativa"
description: "Recoge métricas del runtime, configura monitores acotados e interpreta los valores según el proceso y las observaciones que los produjeron."
---

Las métricas convierten numerosas observaciones del runtime en valores que tu aplicación puede comparar a lo largo del tiempo. Un contador registra cuántas veces ha ocurrido algo; un histograma recoge valores medidos, como una duración; y un gauge representa una observación actual, como las sesiones activas que se están siguiendo. Un monitor del runtime utiliza un conjunto acotado de observaciones para calcular una proporción, un percentil o una señal de diagnóstico.

ExecKernel proporciona adaptadores de métricas y monitores pasivos. Tu aplicación decide cuánto viven, recoge sus salidas y las envía al sistema de monitorización que opera. Esas decisiones determinan si un valor describe una ejecución de PHP, un worker de larga duración o un agregado construido fuera del motor.

## Conectar un recolector al runtime

`MetricsAdapterInterface` tiene tres operaciones: `incrementCounter()`, `observeHistogram()` y `setGauge()`. `PrometheusMetricsAdapter` las implementa mediante un `CollectorRegistry` del cliente PHP de Prometheus. Elegir el almacenamiento del registro es una decisión distinta de elegir el adaptador de ExecKernel.

Aquí, el cliente PHP de Prometheus instalado aporta un registro en memoria:

```php
    $registry = new CollectorRegistry(new InMemory(), false);
    $metrics = new PrometheusMetricsAdapter($registry, maxSeriesPerMetric: 128);
    $engine = (new ExecKernelFactory())->build(metricsCollector: $metrics);
```

Entrega el adaptador una vez al construir el motor. Factory conecta los componentes del runtime y su proyección compartida de métricas; no necesitas registrar otro listener de contadores por componente. Si no se proporciona un adaptador, el recolector nulo no registra valores.

La elección de `InMemory` permite que el ejemplo inspeccione todos los valores de una ejecución. No envía datos a un servidor Prometheus ni los comparte con otro worker PHP. `RenderTextFormat::render($registry->getMetricFamilySamples())` puede generar el formato de exposición de Prometheus; tu aplicación sigue siendo responsable del endpoint o transporte que permita recoger esas muestras.

## Elegir las medidas por su significado y unidad

La proyección integrada del runtime utiliza un esquema fijo de labels para cada métrica. `graph_code` y `graph_version` identifican la definición observada; otras dimensiones describen un nodo, una arista, un idioma o una categoría de error. Los identificadores individuales de sesión, operación y traza no se utilizan como labels de métricas.

| Métrica | Tipo y unidad | Qué describe |
| --- | --- | --- |
| `ek_navigation_attempts_total` | Contador, intentos | Intentos de navegación observados para una arista seleccionada. |
| `ek_navigation_success_total` / `ek_navigation_total` | Contadores, transiciones | Resultados de navegación publicados correctamente. Ambos nombres cuentan la transición completada; no sumes uno con el otro. |
| `ek_navigation_blocked_total` | Contador, elecciones bloqueadas | Fallos de reglas durante `choose` o `navigate`; evaluar una regla al presentar opciones no cuenta como elección bloqueada. |
| `ek_navigation_latency_ms` | Histograma, milisegundos | Duración de navegación aportada por la medición del runtime. |
| `ek_render_latency_ms` | Histograma, milisegundos | Duración de construcción del payload. |
| `ek_session_started_total` / `ek_session_finished_total` | Contadores, sesiones | Inicios y llegadas a terminal publicados que ha observado esta proyección. |
| `ek_session_active_total` | Gauge, sesiones | Sesiones distintas que el listener ha observado activas y todavía sigue. Aunque su nombre termine en `total`, es un gauge. |
| `ek_session_duration_seconds` | Histograma, segundos | Diferencia entre las marcas de creación y actualización del estado completado. |
| `ek_graph_load_seconds` | Histograma, segundos | Duración del loader, convertida desde su medición en milisegundos. |

Comprueba la unidad antes de comparar histogramas: navegación y construcción de payload usan milisegundos; las métricas de sesión y carga anteriores usan segundos. Un gauge de sesiones activas no es un censo de la base de datos de sesiones. Un worker que nunca ha observado una sesión no puede contarla, y una observación de expiración no demuestra que una persona haya abandonado tu aplicación.

Las medidas de resultados correctos siguen la publicación de eventos. Con `deferEvents: true`, publicar el lote devuelto libera esas observaciones; descartarlo evita su publicación. Una operación fallida sigue produciendo las medidas de diagnóstico que le corresponden. [Logs y registros de auditoría](https://docs.execkernel.org/es/production/logging-audit/) explica la relación con el guardado.

## Añadir un monitor para una pregunta concreta

Un monitor observa el runtime sin modificar su decisión. Su salida utiliza `MonitorTelemetrySinkInterface`, que puede recibir métricas, eventos de diagnóstico y logs. Es una interfaz distinta del recolector de métricas del core: elegir un recolector Prometheus no exporta automáticamente a él toda la salida de los monitores.

Por ejemplo, para saber cuántas **operaciones de elección** han fallado, conserva una ventana de muestras y cuenta sólo los resultados de `choose`:

```php
    $sink = new InMemoryMonitorTelemetrySink(capacity: 100);
    $errorRate = new ErrorRateMonitor(
        thresholdRate: 0.25, minSamples: 2, countedEvents: ['choose'],
        sink: $sink, windowSize: 20,
    );
    $throughput = new ThroughputMonitor(
        intervalSeconds: 60, thresholdCount: 2,
        eventNames: ['choose'], sink: $sink,
    );
    $engine->addMonitor($errorRate);
    $engine->addMonitor($throughput);
```

El monitor de errores espera a tener al menos dos muestras y entonces calcula los fallos divididos por las elecciones observadas en sus últimos veinte resultados. El umbral `0.25` es una configuración del ejemplo para producir una señal de diagnóstico, no un objetivo de servicio recomendado. El monitor de throughput cuenta elecciones en un intervalo configurado de sesenta segundos. Una elección rechazada también es una elección observada para ambos monitores.

`InMemoryMonitorTelemetrySink` conserva listas acotadas para que el ejemplo pueda mostrar `metrics()` y `events()`. Para entregar los datos en producción, implementa el destino de tu servicio de monitorización o utiliza `FlowEventsMonitorTelemetrySink` para publicar diagnósticos bajo `EK:monitor.*`. Esos eventos no alimentan los contadores canónicos de actividad ni vuelven a notificar recursivamente a los monitores.

Si tu aplicación compone directamente un dispatcher compartido, `(new RuntimeMonitorFactory($dispatcher, $config))->registerMonitors($sink)` permite instalar monitores mediante configuración. Las definiciones se sitúan bajo `monitors`, cada definición seleccionada necesita `enabled: true` y el registro debe realizarse antes de las operaciones del runtime. El destino predeterminado es `FlowEventsMonitorTelemetrySink`.

## Leer los valores de una actividad controlada

Vamos a retomar el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/): el nodo `10` ofrece la guía mediante la arista `101` y la práctica mediante la `102`; la práctica requiere `practiceEnabled: true`. El ejemplo inicia una sesión con la práctica desactivada, intenta elegirla una vez y después selecciona correctamente la guía, hasta alcanzar el terminal `20`.

Todas las filas siguientes pertenecen a `graph_code="learning-path"` y `graph_version=""`; esta definición no declara una revisión. El único registro del programa produjo:

| Medida | Valor observado | Interpretación |
| --- | --- | --- |
| Intentos de navegación, arista `102` | `1` | Se intentó la elección de práctica que resultó bloqueada. |
| Navegaciones bloqueadas, arista `102` | `1` | Esa elección falló su condición. |
| Intentos de navegación, arista `101` | `1` | Se intentó elegir la guía. |
| Navegaciones correctas, arista `101` | `1` | Una transición completada llegó a la guía. |
| Sesiones iniciadas / terminadas | `1` / `1` | Este listener observó el inicio y el resultado terminal. |
| Gauge de sesiones activas | `0` | La sesión que seguía ha llegado a un terminal. |
| Count / sum del histograma de duración de sesión | `1` / `10` segundos | Las marcas temporales fijas del ejemplo están separadas por diez segundos. |
| Monitor de errores | `0.5` | Un fallo entre dos elecciones; la configuración excluye el inicio. |
| Monitor de throughput | `0.033333…` elecciones/segundo | Dos elecciones divididas por los sesenta segundos configurados. |

El throughput utiliza el intervalo configurado, no los cinco segundos que separan las dos elecciones de muestra. Los diez segundos de duración de sesión proceden de las marcas temporales proporcionadas, no de una ejecución PHP de diez segundos. Ninguno de esos valores es un benchmark. Utiliza [Rendimiento y benchmarking](https://docs.execkernel.org/es/production/performance-benchmarking/) cuando necesites medir el coste de ejecución bajo una carga definida.

## Elegir otros monitores con un propósito

Los siguientes monitores responden preguntas diferentes sobre el mismo flujo acotado de observaciones. Sus ventanas se separan por grafo y revisión, con dimensiones adicionales de nodo, arista o regla cuando corresponden.

| Monitor | Qué ayuda a investigar |
| --- | --- |
| `LatencyMonitor` | Si las medidas de navegación o construcción de payload son elevadas o presentan picos en su ventana de muestras. |
| `ConditionCostMonitor` | Qué regla y arista presentan duraciones o percentiles altos de evaluación. |
| `HotNodeMonitor` | Qué nodos acumulan muchas visitas observadas dentro de una ventana temporal. |
| `ThroughputMonitor` | Cuántas operaciones configuradas se han observado por intervalo configurado. |
| `ErrorRateMonitor` | Qué proporción de los resultados de las operaciones configuradas ha fallado. |
| `NodeDropMonitor` | Con qué frecuencia las estancias seguidas localmente en un nodo se resuelven mediante una expiración observada. No establece abandono del usuario. |
| `RuleBlockMonitor` | Qué proporción de las evaluaciones muestreadas de una regla en una arista ha bloqueado. |
| `ConversionDiveMonitor` | Si ha disminuido la finalización entre los inicios observados localmente cuya finalización o expiración se observó después. |
| `CycleStormMonitor` | Cuántas detecciones de ciclo se han producido dentro de una ventana temporal. |
| `CycleSuspicionMonitor` | Si los historiales observados consecutivamente repiten un patrón de nodos `A-B-A-B`. Es una señal de sospecha, no la decisión del cycle breaker. |
| `PerformanceMonitor` | Si un percentil de duración ha empeorado respecto a la ventana completa de muestras anterior. |
| `RulePressureMonitor` | Cuántas condiciones hay declaradas, de media, en las aristas que se intentan recorrer. No cuenta cuántas se llegaron a evaluar antes de un cortocircuito. |

Los límites de almacenamiento afectan a la interpretación. Los monitores conservan un número acotado de grupos, sesiones y muestras; `diagnostics()` informa de lo que siguen y de las observaciones descartadas. `flush()` borra su estado acumulado. El modo `lightweight` suprime las alertas de diagnóstico y, en los monitores que los calculan por separado, los resultados adicionales de percentiles. Elige ventanas y umbrales según el tráfico y la pregunta que tenga tu aplicación.

El listener de métricas del runtime y el adaptador Prometheus también limitan la cardinalidad de las series. Una serie es una métrica junto con una combinación de valores de sus labels. `maxSeriesPerMetric` controla el límite del adaptador, y `droppedSeries()` cuenta intentos rechazados de admitir nuevas series; varios intentos con una misma combinación rechazada pueden incrementarlo de nuevo. La proyección del runtime tiene sus propios límites. Mantén estables los nombres de grafos y revisiones; añadir identificadores de sesión o rutas sin normalizar a labels propios puede crear una serie por petición e impedir una agregación útil.

## Conservar el alcance de la recogida entre procesos

Un recolector o monitor en memoria sólo conoce lo que han observado los objetos de ese proceso. Volver a crear la aplicación reinicia su estado local; otro worker tiene otro conjunto de observaciones. Mantén visible ese alcance al monitorizar el despliegue, incluida la identidad de proceso o instancia que añada tu sistema de recogida.

![Dos procesos PHP mantienen observaciones separadas en memoria. Tu aplicación aporta exportación o almacenamiento compartido antes de que un recolector externo pueda reunir las medidas del despliegue.](../../assets/production/cards-08/metrics-scope-es.svg)

Para obtener totales del despliegue, proporciona una recogida que cubra cada proceso productor, o utiliza almacenamiento compartido y reglas de exportación apropiadas. Contadores, histogramas y gauges requieren tratamientos distintos: puede tener sentido sumar contadores independientes, pero sumar gauges locales de sesiones activas puede contar una sesión varias veces si la han observado workers distintos. Diseña esa agregación fuera del motor.

`EndpointMetricsRegistry`, en la API, es otro registro en memoria. Las métricas HTTP están desactivadas por defecto. En un host propio de larga duración, proporciona explícitamente `metricsRegistry: new EndpointMetricsRegistry()` a `createApp()` para habilitar la recogida y registrar la ruta interna; omitirlo o pasar `null` desactiva ambos. Su controlador `GET /internal/metrics` devuelve los campos JSON `counts`, `latency_totals`, `latency_counts` y `error_counts`. Los totales de latencia HTTP están en **segundos**; divide cada total por su número de muestras correspondiente para obtener la media observada. Son observaciones de respuestas HTTP, separadas de las métricas del runtime del core anteriores.

La ruta muestra el registro asociado a la aplicación que la atiende. En una aplicación embebida de larga duración, puede reflejar peticiones anteriores gestionadas por el mismo objeto de aplicación. En un despliegue PHP-FPM convencional, cada petición puede ejecutar un bootstrap que cree un registro nuevo. Consultar `/internal/metrics` no agrega por tanto todos los workers ni recupera las métricas locales de peticiones anteriores.

El despliegue Docker standalone incluido no expone `/internal/metrics`: Nginx reenvía las rutas públicas de API y salud, y `DeploymentAccessMiddleware` devuelve `404` para `/internal/`, incluso con un token de API válido. Un `createApp()` embebido registra la ruta solo con activación explícita, sin añadir esa capa de acceso del despliegue. Si la habilitas, tu aplicación debe aportar el diseño de acceso y recogida. Consulta el [ejemplo de protección de ruta](https://docs.execkernel.org/es/production/api-config-access-rate-limits/) antes de exponer métricas. [Despliegue con Docker](https://docs.execkernel.org/es/production/docker-deployment/) explica la frontera del despliegue incluido.

Las comprobaciones de salud responden otra pregunta: si un proceso está vivo o si las dependencias configuradas están listas ahora. `HealthCheckRegistry` permite registrar comprobaciones explícitas; liveness no comprueba dependencias. Una respuesta saludable no sustituye al historial de medidas operativas. [SQLite: copias de seguridad, recuperación y comprobaciones de estado](https://docs.execkernel.org/es/production/sqlite-backup-recovery-health/) desarrolla los procedimientos de readiness y recuperación.

## Ejemplo completo

[metrics-monitoring.php](https://docs.execkernel.org/examples/production/metrics-monitoring.php) incluye el adaptador Prometheus real, los dos monitores, ambas elecciones, las muestras seleccionadas y el texto de exposición generado. Utiliza la [definición learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json) y presupone que tu aplicación ya dispone del cliente PHP de Prometheus.

```sh
php metrics-monitoring.php learning-path.json
```

Los contadores y proporciones anteriores se pueden leer directamente en el informe. Las medidas reales de duración del runtime pueden variar entre ejecuciones; las marcas temporales de observación son fijas para facilitar la interpretación de la duración de sesión y del intervalo del ejemplo.
