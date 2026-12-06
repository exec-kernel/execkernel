---
title: "Comandos, opciones y códigos de salida de la CLI"
description: "Entradas, valores por defecto, formatos de salida y estados de la CLI principal y las herramientas del checkout."
---

La CLI valida e inspecciona grafos, exporta representaciones, gestiona archivos de plantillas, prepara migraciones y genera informes de análisis. Esta referencia identifica el ejecutable y la gramática de argumentos de cada operación para que los scripts de tu aplicación distingan un resultado de un fallo de uso o procesamiento. [Flujos de trabajo con la CLI](https://docs.execkernel.org/es/integration/command-line-workflows/) combina los comandos para resolver tareas.

## Ejecutables y gramática de argumentos

| Contexto de instalación | Invocación |
| --- | --- |
| Aplicación con el paquete Composer instalado | `vendor/bin/execkernel <comando>` |
| Checkout del core con sus dependencias Composer | `php bin/execkernel <comando>` |
| Herramientas auxiliares de ese checkout | `php bin/ek-debug condition …`; `php bin/ek-validate-graph …` |

Composer declara únicamente `bin/execkernel` como binario del paquete. Los dos scripts auxiliares tienen opciones y códigos de salida propios. Si falta el autoloader de Composer, la ejecución termina con `5` antes de procesar el comando.

La CLI principal admite `--help` o `-h` solos, o inmediatamente después del nombre de un comando o subcomando reconocido; muestra la ayuda y sale con `0`. Invocarla sin comando produce `4`. No existe un flag general `--version`. El campo `version` de los envelopes JSON es la constante del contrato CLI `1.0.0`, no el número de release del paquete.

Las opciones aceptan `--nombre=valor` o `--nombre valor`. Las booleanas admiten el flag solo o `1/true/yes/on` y `0/false/no/off`, sin distinguir mayúsculas. Las opciones desconocidas y repetidas fallan; solo los comandos de grafo admiten repetir `--allow-custom-handler`. El parser de grafos también acepta `--` antes de una entrada posicional literal. Scaffold, migración, optimizador y benchmarks no admiten argumentos posicionales arbitrarios.

En las sinopsis, los nombres en mayúsculas como `INPUT` y `PLAN` representan tus rutas o valores.

## Validación, inspección y exportación de grafos

| Comando después de `execkernel` | Resultado |
| --- | --- |
| `validate INPUT [--json]` | Validación estricta del grafo; resumen y advertencias. |
| `lint INPUT [--json]` | Validación del grafo más hallazgos de lint. |
| `explain INPUT [--lang=LANG] [--json]` | Nodos, transiciones y textos para el idioma resuelto. |
| `graph stats INPUT [--json]` | Identidad, campos de versión e idioma y recuentos estructurales. |
| `graph export INPUT --format=FORMAT [--out=PATH]` | Representación codificada en stdout o en un archivo nuevo. |

Estos comandos admiten un archivo de grafo, JSON/YAML en línea o `-` para stdin. Los archivos existentes `.dsl`/`.flowdsl` utilizan el importador FlowDSL; `.json`, `.yaml` y `.yml` seleccionan el parser correspondiente. Las demás entradas se detectan como JSON cuando el primer carácter no blanco es `{` o `[`; en otro caso se usa YAML. Esta detección no selecciona FlowDSL para un documento en línea.

| Opción | Comandos | Valor por defecto y restricción |
| --- | --- | --- |
| `--json` | `validate`, `lint`, `explain`, `graph stats` | `false`; emite el envelope del comando. `graph export` no lo admite. |
| `--lang=LANG` | `explain` y exportaciones Mermaid | Omitido: resolución mediante idiomas disponibles y por defecto. `explain` rechaza el idioma vacío. |
| `--allow-custom-handler=NAME` | Los cinco comandos | Entrada repetible de la allowlist; un nombre vacío falla. |
| `--allowed-custom-handlers=A,B` | Los cinco comandos | Lista separada por comas, combinada con las entradas repetidas y sin duplicados. Omitirla pasa `null`; una lista explícitamente vacía pasa `[]`. |
| `--format=FORMAT` | `graph export` | Obligatorio: `json`, `yaml`/`yml`, `mermaid` o `mermaid-rich`. |
| `--out=PATH` | `graph export` | Omitido: stdout. El destino debe ser nuevo y su directorio padre debe existir. |
| `--orientation=TD\|LR` | Exportaciones Mermaid | `TD`. |
| `--include-webhooks` | `mermaid-rich` | `false`. Obligatorio si una exportación rich contiene configuración webhook. |

Las exportaciones JSON/YAML rechazan `--lang`, `--orientation` y `--include-webhooks`. Una exportación Mermaid visual no admite `--include-webhooks`. Mermaid rich incluye una representación sin pérdida, que puede contener credenciales webhook al solicitarlas explícitamente; elige el destino del archivo teniendo en cuenta su contenido.

La exportación escribe advertencias en stderr para no mezclarlas con el grafo de stdout. Los demás comandos las incluyen en `data.warnings` al usar `--json`. Una advertencia, por sí sola, no cambia a no cero la salida de un lint correcto.

### Resultado concreto de validación

Desde el checkout, la plantilla de onboarding incluida aporta una entrada completa:

```sh
php bin/execkernel validate \
  resources/templates/wizard/wizard_onboarding_v1.1/v1.1/json/graph.json \
  --json
```

Termina con `0`. Estos son los campos relevantes del resultado:

```json
{
  "ok": true,
  "command": "validate",
  "summary": {
    "nodes": 2,
    "edges": 1,
    "terminal_nodes": 1,
    "warnings": 0
  },
  "data": {"warnings": []}
}
```

El extracto omite `version` y el `timestamp` de ejecución del envelope. Añadir un flag desconocido produce salida `4` y `EK-LOADER-004`, con `context.reason = "unknown_option"`.

## Comandos de plantillas

Los tres aceptan `--json`, con valor por defecto `false`.

| Comando | Opciones obligatorias | Opciones y valores por defecto | Salida |
| --- | --- | --- | --- |
| `scaffold list` | Ninguna | `--family`, `--format`, `--status`: sin filtro | Entradas validadas, ordenadas por código y versión. |
| `scaffold init` | `--template`, `--version`, `--family` | `--output=./templates`; `--dry-run=true` | Rutas propuestas y manifiesto pending; escribe solo con `--dry-run=false`. |
| `scaffold export` | `--template`, `--version`, `--format`, `--output` | Ninguna aparte de `--json` | Copia el grafo seleccionado y `README.md` al directorio de salida. |

Las familias son `wizard`, `decision_tree`, `eligibility` y `funnel`. El estado es `pending` o `published`. El formato es `json`, `dsl` o `mermaid`, pero exportar exige además que la plantilla publicada lo declare y lo contenga. Las plantillas incluidas actualmente aportan JSON.

`init` no registra el directorio resultante como otro catálogo de la CLI. Su dry run por defecto comprueba destinos sin escribir. Scaffold puede crear directorios de salida ausentes, rechaza archivos de destino existentes y no permite enlaces simbólicos en el recorrido ni componentes `..`. [Esquema del manifiesto de plantillas](https://docs.execkernel.org/es/reference/template-manifest-schema/) detalla identidad y estructura.

## Comandos de migración

Los snapshots de grafo son archivos JSON. Los planes utilizan el [formato de planes de migración](https://docs.execkernel.org/es/reference/migration-plan/), incluidas sus reglas de lectura de JSON/YAML y `.femig`. Todos los comandos aceptan `--json`, con valor por defecto `false`.

| Comando | Opciones obligatorias | Opciones adicionales | Resultado |
| --- | --- | --- | --- |
| `migrate diff` | `--before`, `--after`, `--version` | `--author`, `--description`, `--output` | Plan propuesto en `data.plan`. |
| `migrate validate` | `--plan`, `--graph` | `--mode` | Valida el candidato materializado sin escribirlo. |
| `migrate apply` | `--plan`, `--graph` | `--mode`, `--output` | `data.graph_snapshot` resultante. |
| `migrate rollback` | `--plan`, `--graph-before`, `--graph-after`, `--rollback-version` | `--mode`, `--author`, `--description`, `--output` | `rollback_plan` y `graph_snapshot` resultante. |
| `migrate list` | `--dir` | `--output` | Nombres ordenados de archivos inmediatos del directorio: `.json`, `.yaml`, `.yml` o `.femig`. |
| `migrate inspect` | `--plan` | `--output` | Plan parseado en `data.plan`. |

`--mode` vale `strict` por defecto y admite `strict` o `loose`. Autor y descripción están ausentes por defecto. `--output` también se omite por defecto; si se aporta, escribe el resultado como JSON en un archivo nuevo cuyo directorio padre debe existir. `--json` controla de forma independiente el envelope de stdout.

La salida de una migración es un artefacto que tu aplicación puede validar y publicar. Estos comandos no actualizan un repositorio de grafos en ejecución ni las sesiones persistentes de los usuarios. Rollback exige los snapshots anterior y posterior; no deshace por sí solo un despliegue no especificado.

## Optimizador

```text
execkernel optimize --graph=JSON \
  [--mode=strict|permissive] \
  [--block-warnings | --max-warnings=N] \
  [--max-paths=N] [--max-work=N]
```

| Opción | Valor por defecto | Valor admitido |
| --- | --- | --- |
| `--graph` | Obligatorio | Fuente JSON admitida por `JsonGraphLoader`. |
| `--mode` | `strict` | `strict` o `permissive`. |
| `--block-warnings` | Las advertencias no hacen fallar | Booleano; `true` hace fallar ante cualquier advertencia en modo strict. |
| `--max-warnings` | Sin umbral | Entero no negativo; incompatible con `--block-warnings`. |
| `--max-paths` | `1000` | Entero `1–1.000.000`. |
| `--max-work` | `100000` | Entero `1–1.000.000`. |

El informe siempre es JSON en stdout; no hay opción `--json`, ruta de salida ni reescritura del grafo. Incluye hallazgos estructurales, semánticos y de simulación. Los límites acotan la exploración, por lo que una simulación incompleta debe interpretarse mediante sus campos de cobertura.

Cuando se produce un informe, los hallazgos fatales dan salida `2`. El modo strict devuelve `1` ante errores o advertencias por encima del umbral elegido; en otro caso, `0`. El modo permissive devuelve `0` salvo que exista un hallazgo fatal. Los fallos de uso o carga tienen su tratamiento propio, incluido `4` o `5`. [Análisis y optimización de grafos](https://docs.execkernel.org/es/production/graph-analysis-optimization/) explica qué permite concluir el informe.

## Informes de rendimiento y comparación

```text
execkernel bench --report --measurement=MEASURED.json \
  --output=REPORT.md [--output-json=REFERENCE.json]

execkernel bench --report \
  [--phpbench=FILE] [--k6=FILE] [--locust=FILE] [--metrics=FILE] \
  --output=REPORT.md [--output-json=REPORT.json] [--template=FILE]

execkernel bench --compare --baseline=BASELINE.json --report=CURRENT.json
```

| Modo | Entradas y valores por defecto | Salida |
| --- | --- | --- |
| Informe medido | `--measurement` y `--output` obligatorios; `--output-json` opcional. No admite mezclar las fuentes de herramientas ni `--template`. | `0` generado; `2` fallo de procesamiento o escritura. |
| Informe combinado | Al menos una fuente entre `--phpbench`, `--k6`, `--locust` y `--metrics`; `--output` obligatorio. JSON y plantilla Markdown personalizada opcionales; sin plantilla se usa la incluida. | `0` generado; `5` fallo de procesamiento o escritura. |
| Comparación | `--baseline` y exactamente una ruta de informe: `--report=PATH` o `--report-path=PATH`. Rechaza opciones de generación. | `0` dentro de la baseline; `1` regresión; `2` datos ausentes/incompatibles o error de lectura/parseo. |

Las combinaciones incorrectas de opciones producen `4`. Los archivos de salida deben ser nuevos; la CLI no trunca informes existentes. `bench` lee mediciones, no ejecuta generadores de carga. Compara registros medidos compatibles y obtenidos con el mismo protocolo, como explica [Rendimiento y benchmarking](https://docs.execkernel.org/es/production/performance-benchmarking/). Un archivo de objetivos históricos no demuestra que se haya medido una baseline.

## Envelopes y códigos comunes de la CLI principal

Con `--json`, el éxito de los comandos ordinarios de grafo, scaffold y migración contiene `ok`, `command`, `version`, `timestamp`, `summary` y `data`. Un fallo contiene `ok: false` y `error` con `ek_code`, `severity`, `message`, `context`, `timestamp` y `hint` opcional. Los timestamps son strings ISO 8601. Exportación, optimizador y bench utilizan las salidas descritas en sus apartados.

| Salida | Correspondencia habitual de la CLI principal |
| --- | --- |
| `0` | Comando correcto. |
| `1` | `EK-VALID-*`, `EK-VALIDATION-*`, `EK-GRAPH-*`, `EK-META-*`, `EK-OUTPUT-*`; también `EK-SEC-LOD-001` y `EK-IMPORT-001/002/004`. |
| `2` | `EK-RULE-*` y `EK-IMPORT-003`. |
| `3` | `EK-SESSION-*`, `EK-STATE-*`, `EK-SELECT-*`, `EK-CYCLE-*` y `EK-RUN-*`. |
| `4` | Uso; `EK-LOADER-*`, `EK-API-*` y `EK-IMPORT-005`. |
| `5` | Fallos internos, `EK-SYS-*`, `EK-INT-*` y familias sin mapeo. |

Optimizador, bench y herramientas auxiliares tienen los significados específicos descritos aquí. No interpretes cualquier `2` como un fallo de regla.

## Herramientas auxiliares del checkout

```text
php bin/ek-validate-graph \
  [--allowed-custom-handlers=A,B] [--allow-custom-handler=NAME] INPUT

php bin/ek-debug condition --graph=INPUT --state=STATE.json --edge=ID \
  [--timestamp=UNIX] [--session-id=ID] [--include-context]
```

`ek-validate-graph` utiliza el parser de grafos y validación estricta. El éxito es JSON con `status: "ok"`, `graph_code` y `warnings`, salida `0`. Los errores de uso, incluidos `--help`/`-h`, producen `1`; los de validación o procesamiento, `2`.

`ek-debug condition` admite el grafo mediante el parser de grafos y un estado de sesión JSON. Solo una de las dos entradas puede usar stdin. Arista y timestamp utilizan enteros con signo en representación canónica. El timestamp vale `state.updated_at` por defecto; `session-id` aporta correlación opcional. `--include-context` es un flag sin valor, ausente por defecto.

El debugger devuelve una observación aislada de solo lectura con `availability`, `allowed`, detalle de condiciones, un resultado `navigation` separado, `timestamp_source` y `effects_executed: false`. No dispone de plugins de aplicación, registro personalizado, store ni sandbox. Una observación válida termina con `0` aunque la opción esté bloqueada o diferida; los fallos de uso producen `1` y los que impiden observar, `2`. La [guía de depuración](https://docs.execkernel.org/es/production/debugging-troubleshooting/) explica su interpretación.
